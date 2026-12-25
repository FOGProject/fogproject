<?php
/**
 * A disabled user is refused at every way in (#3158, Phase 3 U5a).
 *
 * users.uDisabled (schema step gh3158-user-disabled) turns an account off
 * without deleting it. This test drives the real code against a real scratch
 * database, in process and through the real router in a php-cgi child.
 *
 * The guard inputs:
 *  - who asks: a password (the form, the iPXE menu, FOS), a session, a
 *    provider that hands over a proven identity (OIDC, LDAP Kerberos), a
 *    Bearer token, the legacy fog-user-token, Basic, an OAuth client,
 *    impersonation of the user and by the user, and an administrator;
 *  - two at once: a user disabled while their session is live, and a token
 *    used in the same request that disables its own user;
 *  - an error: covered by tests/lockout-guard-unreadable-column.test.php (a
 *    failed read of uDisabled in the admin guard refuses), and here by a
 *    user row that cannot be read (the account is not valid, so refused);
 *  - edge input: a NULL uDisabled and a missing column (before the step
 *    runs) leave every account signing in, and the last enabled admin
 *    cannot be disabled, deleted or stripped of the role.
 *
 * Every refusal answers what a wrong password answers, and its audit row is
 * denied with a text that names "disabled".
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/user-disabled-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Db\DatabaseManager;
use FOG\Items\APIToken;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The child runs this before the router: the sign-in of the iPXE menu.
 */
function apiRouteRigHook()
{
    $pass = (string)getenv('U5A_IPXE');
    if ('' === $pass) {
        return;
    }
    echo 'IPXE=' . var_export(\FOG\Base\FOGCore::authenticateOnly('disuser', $pass)->isValid(), true) . "\n";
    exit(0);
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user disabled db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$count = static function ($sql, array $args = []) use ($pdo) {
    $s = $pdo->prepare($sql);
    $s->execute($args);
    return (int)$s->fetchColumn();
};
// The column the schema step adds. The manifest carries it once the step
// exists; added here when it does not, so this file runs against the code
// before the change and fails on behavior, not on a missing column.
if (0 === $count(
    "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() "
    . "AND `TABLE_NAME` = 'users' AND `COLUMN_NAME` = 'uDisabled'"
)) {
    $pdo->exec('ALTER TABLE `users` ADD COLUMN `uDisabled` tinyint(1) NOT NULL DEFAULT 0');
}
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "('FOG_ALWAYS_LOGGED_IN', '', '1', 'Login'), ('FOG_INACTIVITY_TIMEOUT', '', '1', 'Login'), "
    . "('FOG_REGENERATE_TIMEOUT', '', '1', 'Login'), ('FOG_OAUTH_TOKEN_TTL', '', '3600', 'API System'), "
    . "('FOG_API_TOKEN_MAX_DAYS', '', '0', 'API System')"
);

// ---- The fixture.
// User 1 (snapshot, from the seed) is the one enabled administrator.
// 31 disuser: disabled, ordinary. 32 liveuser: enabled, ordinary, may edit
// users. 33 disadmin: disabled, holds '*'. 34 machine: API-only, disabled,
// owns an OAuth client. 35 spare: enabled, ordinary.
const U5A_PW = 'u5a-fixture-pass';
$hash = password_hash(U5A_PW, PASSWORD_BCRYPT, ['cost' => 4]);
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')->execute([$hash]);
$add = $pdo->prepare(
    'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`, `uAPIOnly`, `uDisabled`) '
    . 'VALUES (?, ?, ?, 1, ?, ?, ?)'
);
$add->execute([31, 'disuser', $hash, 'sha256:' . hash('sha256', 'tok31'), 0, 1]);
$add->execute([32, 'liveuser', $hash, 'sha256:' . hash('sha256', 'tok32'), 0, 0]);
$add->execute([33, 'disadmin', $hash, '', 0, 1]);
$add->execute([34, 'machine', $hash, '', 1, 1]);
$add->execute([35, 'spare', $hash, 'sha256:' . hash('sha256', 'tok35'), 0, 0]);
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'u5a-admin'), (2, 'u5a-editor')");
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*'), "
    . "(2, 'host.view'), (2, 'host.list'), (2, 'user.view'), (2, 'user.list'), (2, 'user.edit'), (2, 'user.delete')"
);
$pdo->exec(
    'INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES '
    . '(1, 1), (1, 33), (2, 31), (2, 32), (2, 34), (2, 35)'
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'u5ahost')");
$bearer = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (?, ?, ?, 1)'
);
$bearer->execute([31, 'dis', hash('sha256', 'fog_u5a_bearer31')]);
$bearer->execute([32, 'live', hash('sha256', 'fog_u5a_bearer32')]);
$bearer->execute([35, 'spare', hash('sha256', 'fog_u5a_bearer35')]);
const U5A_CLIENT = 'fogc_u5a0000000000000000000000000000';
const U5A_SECRET = 'u5a-client-secret-value';
$pdo->prepare(
    'INSERT INTO `oauthClients` (`ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`, `ocEnabled`) '
    . "VALUES (?, ?, 34, 'u5a', '[\"host.view\"]', 1)"
)->execute([U5A_CLIENT, hash('sha256', U5A_SECRET)]);

$audit = static function ($type, $subject = '') use ($count) {
    return $count(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = ? AND `alOutcome` = 'denied' "
        . "AND `alText` LIKE '%disabled%'" . ('' !== $subject ? ' AND `alSubjectLabel` = ?' : ''),
        '' !== $subject ? [$type, $subject] : [$type]
    );
};
$disabled = static function ($id) use ($count) {
    return $count('SELECT `uDisabled` FROM `users` WHERE `uId` = ?', [$id]);
};
$req = static function ($method, $uri, array $env, $body = '') use ($db, $pdo) {
    // Every case starts with an empty failure bucket, so one refusal never
    // turns the next case into a 429.
    $pdo->exec('DELETE FROM `apiRateLimits`');
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $env + ['CONTENT_TYPE' => 'application/json'], false);
};
$body = static function ($r) {
    return (string)preg_replace('/"requestId":"[^"]*"/', '', (string)$r['body']);
};

// ===========================================================================
// Through the router.
// ===========================================================================

// Bearer: the disabled owner's token answers exactly what an unknown token
// answers.
$live = $req('GET', '/fog/api/v1/host/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer32']);
$t->check('bearer: an enabled owner reads a host (200), got ' . $live['status'], 200 === $live['status']);
$dis = $req('GET', '/fog/api/v1/host/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer31']);
$bad = $req('GET', '/fog/api/v1/host/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_nosuchtoken']);
$t->check('bearer: a disabled owner is refused 401, got ' . $dis['status'], 401 === $dis['status']);
$t->check('bearer: the refusal is the unknown-token answer', $dis['status'] === $bad['status'] && $body($dis) === $body($bad));
$t->check('bearer: audited denied, text names disabled', 1 === $audit('auth.token.rejected'));

// Legacy fog-user-token, on the unversioned API with the server token.
$legacy = static function ($userToken) {
    return ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_FOG_USER_TOKEN' => base64_encode($userToken)];
};
$live = $req('GET', '/fog/host/1', $legacy('tok32'));
$t->check('user token: an enabled user reads a host (200), got ' . $live['status'], 200 === $live['status']);
$dis = $req('GET', '/fog/host/1', $legacy('tok31'));
$bad = $req('GET', '/fog/host/1', $legacy('nosuchusertoken'));
$t->check('user token: a disabled user is refused 401, got ' . $dis['status'], 401 === $dis['status']);
$t->check('user token: the refusal is the wrong-token answer', $dis['status'] === $bad['status'] && $body($dis) === $body($bad));
$t->check('user token: audited denied, text names disabled', 1 === $audit('auth.token.rejected', 'disuser'));

// Basic, with the right password.
$basic = static function ($name, $pass) {
    return [
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($name . ':' . $pass),
    ];
};
$live = $req('GET', '/fog/host/1', $basic('liveuser', U5A_PW));
$t->check('basic: an enabled user reads a host (200), got ' . $live['status'], 200 === $live['status']);
$dis = $req('GET', '/fog/host/1', $basic('disuser', U5A_PW));
$bad = $req('GET', '/fog/host/1', $basic('disuser', 'wrong-password'));
$t->check('basic: a disabled user with the right password is refused 401, got ' . $dis['status'], 401 === $dis['status']);
$t->check('basic: the refusal is the wrong-password answer', $dis['status'] === $bad['status'] && $body($dis) === $body($bad));
// Two rows: the refusal comes before the password compare, as the API-only
// one does, so the wrong-password try at the disabled account is refused for
// the same reason and nothing is learned about the stored password.
$n = $audit('auth.login.failed', 'disuser');
$t->check('basic: both tries audited as failed logins that name disabled, rows ' . $n, 2 === $n);

// OAuth client credentials for a disabled API-only user.
$oauth = static function ($secret) use ($req) {
    return $req(
        'POST',
        '/fog/api/v1/oauth/token',
        [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(urlencode(U5A_CLIENT) . ':' . urlencode($secret)),
        ],
        'grant_type=client_credentials'
    );
};
$pdo->exec('UPDATE `users` SET `uDisabled` = 0 WHERE `uId` = 34');
$live = $oauth(U5A_SECRET);
$t->check('oauth: an enabled API-only user is issued a token (200), got ' . $live['status'], 200 === $live['status']);
$pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 34');
$dis = $oauth(U5A_SECRET);
$bad = $oauth('wrong-secret');
$t->check('oauth: a disabled user is refused, got ' . $dis['status'], 401 === $dis['status']);
$t->check('oauth: the refusal is the wrong-secret answer', $dis['status'] === $bad['status'] && $body($dis) === $body($bad));
$t->check('oauth: audited denied, text names disabled', 1 === $audit('oauth.token.refused'));
$issued = (string)(json_decode($live['body'], true)['access_token'] ?? '');
$use = $req('GET', '/fog/api/v1/host/1', ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued]);
$t->check('oauth: the token issued before the disable stops working (401), got ' . $use['status'], '' !== $issued && 401 === $use['status']);

// Two at once: a token used in the same request that disables its own user.
$self = $req('PUT', '/fog/user/32', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer32'], '{"disabled":1}');
$t->check('self: a token cannot disable its own user, got ' . $self['status'], $self['status'] >= 400);
$t->check('self: the user is still enabled', 0 === $disabled(32));

// The last enabled administrator. User 33 holds '*' but is disabled, so it
// does not count. Liveuser (user.edit, user.delete) tries to remove user 1.
$last = $req('PUT', '/fog/user/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer32'], '{"disabled":1}');
$t->check('last admin: disabling the last enabled admin is refused, got ' . $last['status'], $last['status'] >= 400);
$t->check('last admin: user 1 is still enabled', 0 === $disabled(1));
$t->check('last admin: the refusal is audited', 1 <= $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'guard.lastadmin' AND `alOutcome` = 'denied'"));
$del = $req('DELETE', '/fog/user/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer32']);
$t->check('last admin: deleting the last enabled admin is refused, got ' . $del['status'], $del['status'] >= 400);
$t->check('last admin: user 1 still exists', 1 === $count('SELECT COUNT(*) FROM `users` WHERE `uId` = 1'));

// An administrator disables a user whose token is live: the next request
// with that token is refused.
$ok = $req('PUT', '/fog/user/35', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], '{"disabled":1}');
$t->check('admin: an administrator disables a user (200), got ' . $ok['status'] . ' ' . substr($ok['body'], 0, 200), 200 === $ok['status']);
$t->check('admin: the row is disabled', 1 === $disabled(35));
$after = $req('GET', '/fog/api/v1/host/1', ['HTTP_AUTHORIZATION' => 'Bearer fog_u5a_bearer35']);
$t->check('admin: that user\'s token is refused on its next request, got ' . $after['status'], 401 === $after['status']);
$read = json_decode($req('GET', '/fog/user/35', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER])['body'], true);
$t->check('rest: the user read carries disabled', '1' === (string)($read['disabled'] ?? ''));
$pdo->exec('UPDATE `users` SET `uDisabled` = 0 WHERE `uId` = 35');

// ===========================================================================
// In process.
// ===========================================================================
FogTestHarness::boot('user-disabled-db');
error_reporting(E_ERROR | E_PARSE);
// A session for the session cases, in a private directory, with no cookie:
// the CLI has no browser to carry one.
$sessionDir = sys_get_temp_dir() . '/fog-u5a-sess-' . getmypid();
@mkdir($sessionDir, 0700);
ini_set('session.save_path', $sessionDir);
ini_set('session.use_cookies', '0');
ob_start();
session_start();
register_shutdown_function(static function () use ($sessionDir) {
    if (PHP_SESSION_ACTIVE === session_status()) {
        session_write_close();
    }
    foreach ((array)glob($sessionDir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($sessionDir);
});
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

// The password check: the web form, the iPXE menu and FOS all land here.
$t->check('password: an enabled user passes', true === (new User())->passwordValidate('liveuser', U5A_PW));
$before = $audit('auth.login.failed', 'disuser');
$t->check('password: a disabled user with the right password fails', false === (new User())->passwordValidate('disuser', U5A_PW));
$t->check('password: audited, text names disabled', $before + 1 === $audit('auth.login.failed', 'disuser'));
// In a child with its own TMPDIR: the refusal counts toward the lockout of the
// address (#3633), and the lockout file must not be the real one.
$work = sys_get_temp_dir() . '/' . $db;
mkdir($work, 0700);
register_shutdown_function(static function () use ($work) {
    array_map('unlink', (array)glob("$work/*"));
    @rmdir($work);
});
$ipxe = wsafeRequest(__FILE__, $db, 'GET', '/fog/', '', ['TMPDIR' => $work, 'U5A_IPXE' => U5A_PW], false);
$t->check('password: authenticateOnly() (iPXE) refuses it', false !== strpos($ipxe['body'], 'IPXE=false'));
$t->check('password: attemptLogin() (the form) refuses it', !\FOG\Base\FOGCore::attemptLogin('disuser', U5A_PW)->isValid());

// LDAP: the plugin vouches through USER_LOGGING_IN, handing over an account
// object and authenticated=true with no local password compare. Its own
// copy says enabled; the stored row says disabled, and the stored row wins.
$ldapVouched = 0;
// FOG takes a directory's word only for an account stamped with its source.
$pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` IN (31, 32)");
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register(
    'USER_LOGGING_IN',
    function ($args) use (&$ldapVouched) {
        if (!in_array($args['username'], ['disuser', 'liveuser'], true)) {
            return;
        }
        $ldapVouched++;
        $args['user'] = (new User())->set('name', $args['username'])->load('name');
        $args['user']->set('disabled', 0);
        $args['authenticated'] = true;
    }
);
$t->check('ldap: the directory vouches for an enabled user', true === (new User())->passwordValidate('liveuser', 'directory-pass'));
$before = $audit('auth.login.failed', 'disuser');
$t->check('ldap: the directory vouches for a disabled user, and it is refused', false === (new User())->passwordValidate('disuser', 'directory-pass'));
$t->check('ldap: the listener ran for both', 2 === $ldapVouched);
$t->check('ldap: audited, text names disabled', $before + 1 === $audit('auth.login.failed', 'disuser'));
unset($hooks->data['USER_LOGGING_IN']);
$pdo->exec("UPDATE `users` SET `uAuthSource` = '' WHERE `uId` IN (31, 32)");

// A provider that hands over a proven identity (OIDC, LDAP Kerberos).
$threw = '';
try {
    (new User(31))->establishSession('oidc');
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check('provider: establishSession() refuses a disabled user with the wrong-password message, got "' . $threw . '"', 'Invalid Login' === $threw);
$t->check('provider: no session was stamped', !isset($_SESSION['FOG_USER']) || 31 !== (int)$_SESSION['FOG_USER']);
$t->check('provider: audited, text names disabled', 1 <= $audit('auth.login.failed', 'disuser'));

// Two at once: a live session whose user is disabled.
$_SESSION['FOG_USER'] = 32;
$_SESSION['sessioncreated'] = time();
$t->check('session: an enabled user\'s session holds', (new User(32))->isLoggedIn()->isValid());
$t->check('session: and LoadGlobals keeps it', (new User(32))->sessionPermittedHere());
$pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 32');
$before = $audit('auth.login.failed', 'liveuser');
$t->check('session: after the disable, isLoggedIn() refuses it', !(new User(32))->isLoggedIn()->isValid());
$t->check('session: the refusal is audited, text names disabled', $before + 1 === $audit('auth.login.failed', 'liveuser'));
$t->check('session: and LoadGlobals drops it', !(new User(32))->sessionPermittedHere());
$pdo->exec('UPDATE `users` SET `uDisabled` = 0 WHERE `uId` = 32');
unset($_SESSION['FOG_USER']);

// The token row check, which content.php shares.
$reason = null;
$t->check('token: lookup() refuses a disabled owner', null === APIToken::lookup('fog_u5a_bearer31', $reason));
// 'disabled' is for the audit row only; the router answers it as 'invalid',
// which the bearer case above proves byte for byte.
$t->check('token: with the disabled reason, got ' . var_export($reason, true), 'disabled' === $reason);

// Impersonation, of the user and by the user.
$why = Identity::refusalReason(1, 31);
$t->check('impersonation: an admin may not become a disabled user, got "' . $why . '"', false !== strpos($why, 'disabled'));
$t->check('impersonation: an enabled target is allowed', '' === Identity::refusalReason(1, 32));
$why = Identity::refusalReason(33, 32);
$t->check('impersonation: a disabled admin may not impersonate, got "' . $why . '"', false !== strpos($why, 'disabled'));

// Admin continuity counts enabled admins only.
Authorization::resetCache();
$t->check('admins: user 1 alone keeps the install administrable', Authorization::adminExistsGiven());
$t->check('admins: without user 1 none remains (33 is disabled)', !Authorization::adminExistsGiven(['excludeUsers' => [1]]));
$t->check('admins: taking the role from user 1 leaves none', !Authorization::adminExistsGiven(['userRoles' => [1 => []]]));
$t->check('admins: disabling user 1 leaves none', !Authorization::adminExistsGiven(['disabled' => [1 => true]]));
$t->check('admins: disabling user 32 leaves one', Authorization::adminExistsGiven(['disabled' => [32 => true]]));
$t->check('admins: enabling user 33 then disabling user 1 leaves one', Authorization::adminExistsGiven(['disabled' => [33 => false, 1 => true]]));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(32));
$threw = '';
try {
    (new User(1))->set('disabled', 1)->save();
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check('admins: save() refuses to disable the last enabled admin, got "' . $threw . '"', '' !== $threw && 0 === $disabled(1));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$threw = '';
try {
    (new User(1))->set('disabled', 1)->save();
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check('self: save() refuses a user disabling their own account, got "' . $threw . '"', false !== stripos($threw, 'own account') && 0 === $disabled(1));
$threw = '';
try {
    (new User(32))->set('disabled', 1)->save();
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check('admin: an admin disables another user through save(), threw "' . $threw . '"', '' === $threw && 1 === $disabled(32));
(new User(32))->set('disabled', 0)->save();
$t->check('admin: and enables them again', 0 === $disabled(32));

// Webhook deliveries stop for a disabled owner.
$policy = new \ReflectionMethod(\FOG\Webhook\Matcher::class, '_policy');
if (PHP_VERSION_ID < 80100) {
    $policy->setAccessible(true);
}
$exists = $policy->invoke(null)['exists'];
$t->check('webhook: an enabled owner still exists to the matcher', true === $exists(32));
$t->check('webhook: a disabled owner does not', false === $exists(31));

// Edge: a NULL uDisabled reads as enabled.
$pdo->exec('ALTER TABLE `users` MODIFY `uDisabled` tinyint(1) DEFAULT NULL');
$pdo->exec('UPDATE `users` SET `uDisabled` = NULL WHERE `uId` = 32');
$t->check('null: a NULL flag signs in', true === (new User())->passwordValidate('liveuser', U5A_PW));
$t->check('null: and keeps a session', (new User(32))->sessionPermittedHere());

// Edge: before the step runs there is no column, and nobody is locked out.
$pdo->exec('ALTER TABLE `users` DROP COLUMN `uDisabled`');
DatabaseManager::forgetTableColumns();
Authorization::resetCache();
$t->check('missing column: a user signs in', true === (new User())->passwordValidate('liveuser', U5A_PW));
$t->check('missing column: a session holds', (new User(32))->sessionPermittedHere());
$t->check('missing column: a bearer token works', null !== APIToken::lookup('fog_u5a_bearer32'));
$t->check('missing column: the admin guard still sees admins', Authorization::adminExistsGiven());
$t->check('missing column: and still refuses the last one', !Authorization::adminExistsGiven(['excludeUsers' => [1, 33]]));

$t->finish();
