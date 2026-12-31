<?php
/**
 * Rotate and enable of an OAuth client follow the issuer rule (ADR 0054 D6),
 * and the posted-ids reads of the user page (A1, A3).
 *
 * THE RISK. Rotating a client's secret hands the holder of the new secret
 * everything the client may do. Enabling a client brings that power back.
 * oauthclient.edit alone was enough, so an actor who lacked one of a client's
 * scopes could take it over, or could revive a client that holds more than
 * they do. The rule is the one create follows: the actor holds every scope,
 * and the bound user's permissions nest inside the actor's.
 *
 * Each case runs the REAL UserManagement handler in a child process of this
 * script (the handlers answer through jsonSend(), which exits), against a real
 * scratch database, as one actor. The parent then reads the database.
 *
 *  1. An actor who lacks one client scope gets 403 on rotate and on enable,
 *     the secret hash is unchanged, and an access.inline DENIED row names the
 *     client. The answer is never a 200 "0 client(s)".
 *  2. An actor who holds every scope but whose bound user holds more (the
 *     nesting rule) gets the same 403.
 *  3. An actor who holds everything may rotate and enable.
 *  4. Disable and delete stay open to oauthclient.edit and oauthclient.delete
 *     even for an actor who lacks a scope: they hand nothing over.
 *  5. A user the acting user may not reach answers 403, not an empty 200.
 *  6. The remitems list is read through requestParam(), also on the Bearer
 *     card, and not from $_POST.
 *  7. The modal that shows a new secret also shows the token URL (#2942).
 *     It runs before the sites are configured, which is why it sits above 6.
 *
 *  8. While the task types cannot be read, a new client that would carry one
 *     is refused with that reason, and nothing is stored (#4504).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/oauth-client-hand-over.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\OAuthClient;
use FOG\Items\User;
use FOG\Pages\UserManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';

if (isset($argv[1]) && 'child' === $argv[1]) {
    // argv: child <sub> <actor user id> <user page id> <client id> <enabled>
    FogTestHarness::boot('oauth-hand-over-child');
    $database = (string)getenv('FOG_DIRECTORY_TEST_DB');
    $pdo = new \PDO(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
            . ';dbname=' . $database . ';charset=utf8',
        false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
        false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
    directoryTestBindPdodb($pdo);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $actor = new User((int)$argv[3]);
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $actor);
    }
    $GLOBALS['currentUser'] = $actor;
    $_POST = ['remitems' => [(int)$argv[5]], 'enabled' => (string)$argv[6]];
    // filter_input() reads the SAPI's own request and answers null under the
    // CLI. The fixture answers for FOG\Pages, where the handler calls it.
    require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
    $GLOBALS['filter_input_fixture'][INPUT_POST]['enabled'] = (string)$argv[6];
    // What the Create handler reads; the other handlers ignore both.
    $GLOBALS['filter_input_fixture'][INPUT_POST]['newclientname'] = 'created-by-test';
    $GLOBALS['filter_input_fixture'][INPUT_POST]['newclientscopes'] = explode(',', (string)(getenv('OAUTH_SCOPES') ?: 'host.view'));
    $GLOBALS['filter_input_fixture'][INPUT_POST]['newclientmode'] = (string)getenv('OAUTH_MODE');
    ob_start();
    register_shutdown_function(static function () {
        $body = (string)ob_get_clean();
        echo 'CODE=' . http_response_code() . "\n";
        echo 'BODY=' . $body . "\n";
    });
    $page = (new \ReflectionClass(UserManagement::class))->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, new User((int)$argv[4]));
    // A handler may end the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $sub = (string)$argv[2];
    try {
        if ('_' === $sub[0]) {
            // A private renderer (the OAuth clients card, case 7).
            $m = new \ReflectionMethod($page, $sub);
            if (PHP_VERSION_ID < 80100) {
                $m->setAccessible(true);
            }
            $m->invoke($page);
            FogTestHarness::verdict(0);
        }
        $page->$sub();
    } catch (\Throwable $e) {
        echo 'THROWN=' . $e->getMessage() . "\n";
    }
    FogTestHarness::verdict(0);
}

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP oauth client hand over: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('oauth-client-hand-over');
$database = wsafeSetup();
$admin = wsafePdo($database);
putenv('FOG_DIRECTORY_TEST_DB=' . $database);
$t = new FogChecks();

$count = static function ($sql) use ($admin) {
    return (int)$admin->query($sql)->fetchColumn();
};

// Users: 10 is the API-only account the clients are bound to. 31 holds
// oauthclient.edit and host.view only (lacks image.view, a client scope). 32
// holds every client scope but less than the bound user holds. 33 holds
// everything the bound user holds. 35 is the seed admin.
$admin->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES "
    . "(10, 'machine', 'x', 1, 1), (31, 'short', 'x', 1, 0), (32, 'nests-not', 'x', 1, 0), "
    . "(33, 'holds-all', 'x', 1, 0), (35, 'seed-admin', 'x', 1, 0)"
);
$admin->exec(
    "INSERT INTO `roles` (`rID`, `rName`) VALUES (10, 'machine-role'), (31, 'short-role'), "
    . "(32, 'nests-not-role'), (33, 'holds-all-role'), (35, 'admin-role')"
);
$admin->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
    . "(10, 'host.*'), (10, 'image.view'), "
    . "(31, 'oauthclient.edit'), (31, 'oauthclient.delete'), (31, 'host.view'), "
    . "(32, 'oauthclient.edit'), (32, 'host.view'), (32, 'image.view'), "
    . "(33, 'oauthclient.edit'), (33, 'oauthclient.delete'), (33, 'host.*'), (33, 'image.view'), "
    . "(35, '*')"
);
$admin->exec(
    "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES "
    . "(10, 10), (31, 31), (32, 32), (33, 33), (35, 35)"
);
\FOG\Auth\Authorization::resetCache();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
// The client is made by the model, as the UI makes it, by an administrator.
$pdoApp = new \PDO(
    rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
        . ';dbname=' . $database . ';charset=utf8',
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
directoryTestBindPdodb($pdoApp);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(35));
$made = OAuthClient::create(10, 'backup', ['host.view', 'image.view'], 35);
$ocid = (int)($made['client'] ?? new OAuthClient())->get('id');
$t->check('the fixture client was created', $ocid > 0);
$hash = static function () use ($admin, &$ocid) {
    return (string)$admin->query('SELECT `ocSecretHash` FROM `oauthClients` WHERE `ocID` = ' . $ocid)->fetchColumn();
};
$enabled = static function () use ($admin, &$ocid) {
    return (string)$admin->query('SELECT `ocEnabled` FROM `oauthClients` WHERE `ocID` = ' . $ocid)->fetchColumn();
};
$denied = static function () use ($count, &$ocid) {
    return $count(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'access.inline' AND `alOutcome` = 'denied' "
        . "AND `alPermission` = 'oauthclient.edit' AND `alSubjectType` = 'oauthclient' AND `alSubjectID` = $ocid"
    );
};

/**
 * Runs one handler as one actor in a child process.
 *
 * @return array [HTTP code, body]
 */
$run = static function ($sub, $actor, $page, $enable = 1) use (&$ocid) {
    $out = (string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child '
        . escapeshellarg($sub) . ' ' . (int)$actor . ' ' . (int)$page . ' ' . $ocid . ' ' . (int)$enable . ' 2>&1'
    );
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/BODY=(.*)/', $out, $body);
    return [isset($code[1]) ? (int)$code[1] : -1, (string)($body[1] ?? ''), $out];
};

// ---- 8. The task types cannot be read.
$admin->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (10, 'tasktype.1')");
putenv('OAUTH_SCOPES=host.view,tasktype.1');
$stored = $count('SELECT COUNT(*) FROM `oauthClients`');
$admin->exec('RENAME TABLE `taskTypes` TO `taskTypesAway`');
foreach (['custom', 'full'] as $mode) {
    putenv("OAUTH_MODE=$mode");
    list($code, $body, $raw) = $run('userOAuthClientCreatePost', 35, 10);
    $t->check(
        "create ($mode) while the task types cannot be read says so ($code $body)",
        500 === $code && 'The task types could not be read, so nothing was saved. Try again.' === (json_decode($body, true)['error'] ?? '')
    );
    $t->check('...and stores nothing', $stored === $count('SELECT COUNT(*) FROM `oauthClients`'));
}
$admin->exec('RENAME TABLE `taskTypesAway` TO `taskTypes`');
putenv('OAUTH_MODE=custom');
$typeID = $count('SELECT COUNT(*) FROM `taskTypes` WHERE `ttID` = 1');
if ($typeID < 1) {
    $admin->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");
}
list($code, $body, $raw) = $run('userOAuthClientCreatePost', 35, 10);
$t->check("with the task types, the same client is created ($code)", 201 === $code && $stored + 1 === $count('SELECT COUNT(*) FROM `oauthClients`'));
$admin->exec('DELETE FROM `oauthClients` WHERE `ocID` <> ' . $ocid);
if ($typeID < 1) {
    $admin->exec('DELETE FROM `taskTypes` WHERE `ttID` = 1');
}
$admin->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 10 AND `rpName` = 'tasktype.1'");
putenv('OAUTH_SCOPES');
putenv('OAUTH_MODE');

$before = $hash();
// ---- 1. Rotate and enable: an actor who lacks a client scope.
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocID` = ' . $ocid);
$d0 = $denied();
list($code, $body, $raw) = $run('userOAuthClientRotatePost', 31, 10);
$t->check("rotate by an actor who lacks image.view answers 403 (saw $code)", 403 === $code);
$t->check('...the secret hash is unchanged', $before === $hash());
$t->check('...and one access.inline DENIED row names the client', $d0 + 1 === $denied());
$t->check('...and the secret is not in the body', false === strpos($body, 'secret'));
list($code, $body, $raw) = $run('userOAuthClientEnablePost', 31, 10, 1);
$t->check("enable by that actor answers 403, not a 200 with 0 clients (saw $code)", 403 === $code && false === strpos($body, '0 client'));
$t->check('...the client is still disabled', '0' === $enabled());
$t->check('...and a second DENIED row was written', $d0 + 2 === $denied());

// ---- 2. The nesting rule: holds every scope, bound user holds more.
$d1 = $denied();
list($code) = $run('userOAuthClientRotatePost', 32, 10);
$t->check("rotate by an actor whose permissions do not contain the bound user's answers 403 (saw $code)", 403 === $code && $before === $hash());
$t->check('...and one access.inline DENIED row was written', $d1 + 1 === $denied());
list($code) = $run('userOAuthClientEnablePost', 32, 10, 1);
$t->check("enable by that actor answers 403 (saw $code)", 403 === $code && '0' === $enabled());
$t->check('...and a second DENIED row was written', $d1 + 2 === $denied());

// ---- 4. Disable and delete hand nothing over: open to the short actor.
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocID` = ' . $ocid);
list($code, $body) = $run('userOAuthClientEnablePost', 31, 10, 0);
$t->check("disable by the short actor is allowed (saw $code)", 200 === $code && '0' === $enabled() && false !== strpos($body, '1 client(s) disabled'));

// ---- 3. An actor who holds everything may rotate and enable.
list($code, $body) = $run('userOAuthClientEnablePost', 33, 10, 1);
$t->check("enable by an actor who holds everything is allowed (saw $code)", 200 === $code && '1' === $enabled());
list($code, $body) = $run('userOAuthClientRotatePost', 33, 10);
$t->check("rotate by that actor is allowed (saw $code)", 200 === $code && $before !== $hash() && false !== strpos($body, '"secret"'));

// ---- 7. The modal that hands over a new client's ID and secret also shows
// the token URL, the third value the client needs (#2942).
list(, , $raw) = $run('_userOAuthClients', 35, 10);
$t->check(
    'the fresh-secret modal carries a read-only token URL field',
    1 === preg_match(
        '#<input type="text" class="form-control mb-2" readonly id="oauthclient-fresh-url" value="[^"]*/api/v1/oauth/token"/>#',
        $raw
    )
);

// ---- 6. No raw $_POST['remitems'] read in the page: the OAuth card and the
// Bearer card (revoke, enable) all use requestParam().
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/UserManagement.php');
$t->check("UserManagement never reads \$_POST['remitems']", false === strpos($src, "\$_POST['remitems']"));
$t->check('...three reads go through requestParam() (_oauthPosted and the two Bearer handlers)', 3 === substr_count($src, "self::requestParam('remitems', [])"));

// ---- 4b. Delete by the short actor: open to oauthclient.delete.
list($code, $body) = $run('userOAuthClientDeletePost', 31, 10);
$t->check("delete by an actor with oauthclient.delete is allowed even when they lack a scope (saw $code)", 200 === $code && 0 === $count('SELECT COUNT(*) FROM `oauthClients` WHERE `ocID` = ' . $ocid));

// ---- 5. A user the actor may not reach: 403, not an empty 200. Sites are
// configured last, because once any exists an actor with no site reaches no
// user. Actor 33 is granted site 1 and user 10 is a member of site 2 only.
$made = OAuthClient::create(10, 'again', ['host.view', 'image.view'], 35);
$ocid = (int)($made['client'] ?? new OAuthClient())->get('id');
$admin->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'one'), (2, 'two')");
$admin->exec('INSERT INTO `siteRoleGrants` (`srgSiteID`, `srgRoleID`) VALUES (1, 33)');
$admin->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 10)');
$before = $hash();
foreach (
    [
        'userOAuthClientRotatePost' => 'rotate',
        'userOAuthClientEnablePost' => 'enable',
        'userOAuthClientDeletePost' => 'delete'
    ] as $sub => $label
) {
    list($code, $body) = $run($sub, 33, 10, 1);
    $t->check("$label for a user outside the actor's site answers 403, not an empty 200 (saw $code)", 403 === $code);
}
$t->check('...and nothing changed', $before === $hash() && 1 === $count('SELECT COUNT(*) FROM `oauthClients` WHERE `ocID` = ' . $ocid));

// ---- 7. A client for ANOTHER user needs that user's permissions AND sites
// inside the actor's (TokenIssueForm::subsetDenial()), on create, rotate and
// enable. Actor 41 is in site 3. Target 42 is in site 3 only (equal). Target
// 43 is in sites 3 and 4: reachable through site 3, but wider. Actor 44 is
// the self case. The bound users are API-only.
$admin->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (3, 'three'), (4, 'four')");
$admin->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES "
    . "(41, 'site-actor', 'x', 1, 0), (42, 'site-equal', 'x', 1, 1), "
    . "(43, 'site-wider', 'x', 1, 1), (44, 'site-self', 'x', 1, 1)"
);
$admin->exec(
    "INSERT INTO `roles` (`rID`, `rName`) VALUES (41, 'a-role'), (42, 'e-role'), (43, 'w-role'), (44, 's-role')"
);
$admin->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
    . "(41, 'oauthclient.create'), (41, 'oauthclient.edit'), (41, 'host.*'), (41, 'image.view'), "
    . "(42, 'host.*'), (42, 'image.view'), (43, 'host.*'), (43, 'image.view'), "
    . "(44, 'oauthclient.create'), (44, 'host.*'), (44, 'image.view')"
);
$admin->exec(
    "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (41, 41), (42, 42), (43, 43), (44, 44)"
);
$admin->exec(
    "INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (3, 41), (3, 42), (3, 43), (4, 43), (3, 44)"
);
\FOG\Auth\Authorization::resetCache();
$subsetRows = static function ($type, $target) use ($count) {
    return $count(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = '$type' AND `alOutcome` = 'denied' "
        . "AND `alSubjectType` = 'user' AND `alSubjectID` = $target"
    );
};
$clientsOf = static function ($uid) use ($count) {
    return $count("SELECT COUNT(*) FROM `oauthClients` WHERE `ocUserID` = $uid");
};
$subsetMsg = 'You can only set a token for a user whose permissions and sites are within your own.';

// create: wider target refused with no client made; equal and self allowed.
list($code, $body) = $run('userOAuthClientCreatePost', 41, 43);
$t->check("create for a site-outside target answers 403 [$code]", 403 === $code);
$t->check('...with the subset message', false !== strpos($body, 'sites are within your own'));
$t->check('...no client row and no secret in the body', 0 === $clientsOf(43) && false === strpos($body, 'secret'));
$t->check('...one oauthclient.created DENIED row for the target', 1 === $subsetRows('oauthclient.created', 43));
list($code, $body) = $run('userOAuthClientCreatePost', 41, 42);
$t->check("create for an equal target answers 201 with a secret [$code]", 201 === $code && false !== strpos($body, '"secret"') && 1 === $clientsOf(42));
$t->check('...and writes no DENIED row', 0 === $subsetRows('oauthclient.created', 42));
list($code, $body) = $run('userOAuthClientCreatePost', 44, 44);
$t->check("create for self answers 201 [$code]", 201 === $code && 1 === $clientsOf(44));

// rotate and enable: the clients are made by the seed admin.
$madeEq = OAuthClient::create(42, 'eq', ['host.view', 'image.view'], 35);
$madeWide = OAuthClient::create(43, 'wide', ['host.view', 'image.view'], 35);
$ocEq = (int)($madeEq['client'] ?? new OAuthClient())->get('id');
$ocWide = (int)($madeWide['client'] ?? new OAuthClient())->get('id');
$t->check('the site fixture clients were created', $ocEq > 0 && $ocWide > 0);
$admin->exec("UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocID` IN ($ocEq, $ocWide)");
$ocid = $ocWide;
$before = $hash();
list($code, $body) = $run('userOAuthClientRotatePost', 41, 43);
$t->check("rotate for a site-outside target answers 403 [$code]", 403 === $code && false !== strpos($body, 'sites are within your own'));
$t->check('...the secret is unchanged and not in the body', $before === $hash() && false === strpos($body, '"secret"'));
$t->check('...one oauthclient.rotated DENIED row', 1 === $subsetRows('oauthclient.rotated', 43));
list($code, $body) = $run('userOAuthClientEnablePost', 41, 43, 1);
$t->check("enable for a site-outside target answers 403 [$code]", 403 === $code && '0' === $enabled());
$t->check('...one oauthclient.enabled DENIED row', 1 === $subsetRows('oauthclient.enabled', 43));
$ocid = $ocEq;
$before = $hash();
list($code, $body) = $run('userOAuthClientRotatePost', 41, 42);
$t->check("rotate for an equal target answers 200 [$code]", 200 === $code && $before !== $hash());
list($code, $body) = $run('userOAuthClientEnablePost', 41, 42, 1);
$t->check("enable for an equal target answers 200 [$code]", 200 === $code && '1' === $enabled());
$t->check('...and neither writes a DENIED row', 0 === $subsetRows('oauthclient.rotated', 42) && 0 === $subsetRows('oauthclient.enabled', 42));

// ---- D1 and T4, by source: the FOG Configuration token grid marks a client
// token as the user tab does, and the TTL bounds have one owner.
$cfg = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php');
$cfgJs = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/apitokens/fog.apitokens.list.js');
// The token grid moved out of FOGConfigurationPage into its own page class.
$tokPage = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/ApiTokenManagement.php');
$t->check("the API Tokens grid sends the 'oauth' mark and its script draws it (D1)", false !== strpos($tokPage, "'oauth' => \$token['clientID'] > 0 ? 1 : 0") && false !== strpos($cfgJs, 'text-bg-info">OAuth</span>'));
$t->check('the TTL bounds in the settings page are the OAuthClient constants (T4)', false !== strpos($cfg, "'min' => OAuthClient::MIN_TTL") && false !== strpos($cfg, "'max' => OAuthClient::MAX_TTL"));
$tokenSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/OAuthToken.php');
$t->check('OAuthToken holds no copy of the 60 second floor (T4)', false === strpos($tokenSrc, 'MIN_LIFETIME') && false !== strpos($tokenSrc, 'OAuthClient::MIN_TTL'));

$t->finish();
