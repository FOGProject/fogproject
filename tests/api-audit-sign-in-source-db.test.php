<?php
/**
 * The audit log says how an API request signed in (#3803).
 *
 * THE RISK. A change through the API had an empty sign-in source, so the audit
 * log did not say which kind of credential made it. The name must be right for
 * each credential, must not stay for the next request, and must never be read
 * to decide access.
 *
 * Each request runs in a php-cgi child, through the real router and the real
 * sign-in, against a real scratch database (tests/lib/api-write-safety-db.php).
 *
 *  1. One change with each credential the API accepts, on each prefix.
 *  2. A browser session keeps its source, on a page and on the API.
 *  3. Two requests in one PHP process, and an explicit authSource.
 *  4. A refused request writes the row it wrote before #3803.
 *  5. No row holds a credential, and only Audit reads the name.
 *
 * MUTATION-VERIFIED:
 *
 *   Audit::_authSource() of before #3803          -> 1 and 3 red
 *   no reset in RouteAuth::_openRequest()         -> 3 red
 *   Audit::_authSource() asks the session first   -> 1 red (v2 with a session)
 *   Audit::_authSource() never asks the session   -> 2 and 3 red
 *   _requireNetwork() names no source             -> 4 red
 *   a refused user token in the subject label     -> 5 red
 *   RouteAuth tests $_authSource                  -> 5 red
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN=... php tests/api-audit-sign-in-source-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Items\User;
use FOG\Router\RouteAuth;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Opens API requests one after the other in this process, with a row after each.
 *
 * @return void
 */
function aasOneProcess()
{
    FogTestHarness::setStatic('FOGBase', 'mySchema', FOG_SCHEMA);
    FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'GET');
    FogTestHarness::setStatic('FOGBase', 'ajax', false);
    $open = static function ($uri, $userID, $bearer) {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if ('' !== $bearer) {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }
        FogTestHarness::setStatic('FOGBase', 'requesturi', $uri);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($userID));
        RouteAuth::_openRequest();
    };
    $open('/fog/host/1', 0, WSAFE_BEARER);
    Audit::record(['type' => 'aas.first']);
    Audit::record(['type' => 'aas.explicit', 'authSource' => 'retention']);
    Audit::record(['type' => 'aas.explicit.empty', 'authSource' => '']);
    // A route that needs no sign-in, then the session of a person.
    $open('/fog/system/info', 0, '');
    Audit::record(['type' => 'aas.public']);
    $open('/fog/host/1', 0, WSAFE_BEARER);
    session_id('aas' . getmypid());
    $_SESSION['FOG_AUTH_SOURCE'] = 'oidc';
    $open('/fog/host/1', 1, '');
    Audit::record(['type' => 'aas.session']);
}

/**
 * Runs in the child, after the database is bound and before the router.
 *
 * @return void
 */
function apiRouteRigHook()
{
    $sessions = (string)getenv('AAS_SESSION_DIR');
    if ('' !== $sessions) {
        session_save_path($sessions);
        session_start();
        $_SESSION['FOG_AUTH_SOURCE'] = 'oidc';
        $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'aas-csrf';
    }
    if ('page' === getenv('AAS_CASE')) {
        Audit::record(['type' => 'aas.page']);
        exit(0);
    }
    if ('process' === getenv('AAS_CASE')) {
        aasOneProcess();
        exit(0);
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api audit sign-in source: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')
    ->execute([password_hash('right-password', PASSWORD_BCRYPT, ['cost' => 4])]);
$pdo->prepare('INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`) VALUES (3, ?, ?, 0)')
    ->execute(['noapi', password_hash('right-password', PASSWORD_BCRYPT, ['cost' => 4])]);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'aashost')");
// An OAuth client signs in as an API-only user.
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 2');
$pdo->exec(
    'INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`)'
    . " VALUES (7, 'aasclient', 'x', 2, 'aasclient', '[\"*\"]')"
);
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atClientID`) VALUES (2, ?, ?, 1, 7)')
    ->execute(['of a client', hash('sha256', 'fog_aas_client_token')]);

$sessions = (string)tempnam(sys_get_temp_dir(), 'aas');
unlink($sessions);
mkdir($sessions, 0700);
register_shutdown_function(static function () use ($sessions) {
    array_map('unlink', (array)glob($sessions . '/*'));
    @rmdir($sessions);
});

$all = [];
$rows = static function () use ($pdo, &$all) {
    // Every column, for the search for a credential.
    $all[] = $pdo->query('SELECT * FROM `auditLog`')->fetchAll(\PDO::FETCH_ASSOC);
    $rows = $pdo->query(
        'SELECT `alType`, `alOutcome`, `alAuthSource`, `alCreatedBy`, `alSubjectType`, `alSubjectID`, `alText`'
        . ' FROM `auditLog` ORDER BY `alID`'
    )->fetchAll(\PDO::FETCH_NUM);
    // PDO gives an integer as text before PHP 8.1.
    foreach ($rows as &$row) {
        $row[5] = (int)$row[5];
    }

    return $rows;
};
$send = static function ($method, $uri, array $headers) use ($db, $pdo) {
    $pdo->exec('DELETE FROM `auditLog`');
    $body = 'GET' === $method ? '' : '{"description":"aas ' . uniqid() . '"}';

    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers, false);
};
$same = static function ($what, $want, $got) use ($t) {
    $t->check($what . ' (got: ' . json_encode($got) . ')', $want === $got);
};

$server = ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken')];
$basic = static function ($name, $pass) {
    return ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($name . ':' . $pass)];
};
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
$client = ['HTTP_AUTHORIZATION' => 'Bearer fog_aas_client_token'];
$userToken = $server + ['HTTP_FOG_USER_TOKEN' => base64_encode('usertoken')];
$session = ['SNAP_SESSION' => '1', 'AAS_SESSION_DIR' => $sessions, 'HTTP_X_CSRF_TOKEN' => 'aas-csrf'];

// ---- 1. one change with each credential --------------------------------------
foreach ([
    'the token pair' => ['PUT', '/fog/host/1', $userToken, 'user-token'],
    'the token pair on v1' => ['PUT', '/fog/api/v1/host/1', $userToken, 'user-token'],
    'Basic auth' => ['PUT', '/fog/host/1', $server + $basic('snapshot', 'right-password'), 'basic'],
    'Basic auth on v1' => ['PUT', '/fog/api/v1/host/1', $server + $basic('snapshot', 'right-password'), 'basic'],
    'a Bearer token' => ['PUT', '/fog/host/1', $bearer, 'bearer'],
    'a Bearer token on v1' => ['PUT', '/fog/api/v1/host/1', $bearer, 'bearer'],
    'a Bearer token on v2' => ['PATCH', '/fog/api/v2/hosts/1', $bearer, 'bearer'],
    'the Bearer token of an OAuth client' => ['PUT', '/fog/api/v1/host/1', $client, 'bearer', 'second'],
    // v2 drops the session, so the token signed the request in.
    'a Bearer token on v2 with a session' => ['PATCH', '/fog/api/v2/hosts/1', $bearer + $session, 'bearer'],
    // ---- 2. the session ----
    'a browser session on the API' => ['PUT', '/fog/host/1', $session, 'oidc'],
    'a browser session with a Bearer token' => ['PUT', '/fog/host/1', $session + $bearer, 'oidc'],
] as $name => $case) {
    list($method, $uri, $headers, $want) = $case;
    $r = $send($method, $uri, $headers);
    $got = $rows();
    $t->check($name . ' makes the change: ' . $r['status'], 200 === $r['status']);
    $same($name, [['access.api', 'allowed', $want, $case[4] ?? 'snapshot', 'host', 1, '']], $got);
}
$send('GET', '/fog/', $session + ['AAS_CASE' => 'page']);
$same('a row of a page', ['aas.page', 'oidc'], [$rows()[0][0] ?? null, $rows()[0][2] ?? null]);

// ---- 3. two requests in one process ------------------------------------------
$send('GET', '/fog/', ['AAS_CASE' => 'process', 'HTTPS' => 'on']);
$same(
    'each row has the source of its own request',
    [
        'aas.first' => 'bearer',
        'aas.explicit' => 'retention',
        'aas.explicit.empty' => '',
        'aas.public' => '',
        'aas.session' => 'oidc',
    ],
    array_column($rows(), 2, 0)
);

// ---- 4. a refused request ----------------------------------------------------
$rejected = static function ($subject, $source) {
    return ['auth.token.rejected', 'denied', $source, '(system)', $subject, 0, ''];
};
foreach ([
    'a wrong server token' => [['HTTP_FOG_API_TOKEN' => base64_encode('aas-refused')], [$rejected('system', 'api-token')]],
    'a wrong Bearer token' => [['HTTP_AUTHORIZATION' => 'Bearer fog_aas_refused'], [$rejected('user', 'bearer')]],
    'a wrong user token' => [
        $server + ['HTTP_FOG_USER_TOKEN' => base64_encode('aas-refused')],
        [$rejected('user', 'user-token')]
    ],
    'a wrong password' => [
        $server + $basic('snapshot', 'aas-refused'),
        [['auth.login.failed', 'denied', '', 'snapshot', 'user', 0, '']]
    ],
    'an account with no API access' => [
        $server + $basic('noapi', 'right-password'),
        [['auth.api.denied', 'denied', 'basic', 'noapi', 'user', 3, '']]
    ],
    'no credential' => [[], []],
] as $name => list($headers, $want)) {
    $r = $send('PUT', '/fog/host/1', $headers);
    $got = $rows();
    $t->check($name . ' is a 401: ' . $r['status'], 401 === $r['status']);
    $same($name, $want, $got);
}
// Signed in, but without the permission: the row says how.
$r = $send('PUT', '/fog/host/1', $bearer + ['SNAP_PERMS' => 'host.view']);
$same(
    'a change the caller may not make',
    [403, [['access.api', 'denied', 'bearer', 'snapshot', 'host', 1, '']]],
    [$r['status'], $rows()]
);
// A refused user token, then a password that is right.
$r = $send('PUT', '/fog/host/1', ['HTTP_FOG_USER_TOKEN' => base64_encode('aas-refused')] + $server + $basic('snapshot', 'right-password'));
$same(
    'a wrong user token, then the right password',
    [200, 'user-token', 'basic'],
    array_merge([$r['status']], array_column($rows(), 2))
);
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rAllowedNetworks`) VALUES (1, 'elsewhere', '198.51.100.0/24')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)');
$r = $send('PUT', '/fog/host/1', $bearer);
$t->check('a network the role does not allow is a 403: ' . $r['status'], 403 === $r['status']);
$same(
    'a network the role does not allow',
    [['auth.api.denied', 'denied', 'network', 'snapshot', 'user', 1, '']],
    $rows()
);

// ---- 5. what must not be there -----------------------------------------------
$changes = $pdo->query('SELECT * FROM `auditChange`')->fetchAll(\PDO::FETCH_ASSOC);
$t->check('the changes wrote rows to search', count($changes) > 0);
$text = (string)json_encode([$all, $changes]);
foreach (['servertoken', 'usertoken', WSAFE_BEARER, 'fog_aas_client_token', 'fog_aas_refused', 'aas-refused', 'right-password'] as $secret) {
    $t->check(
        'no row holds ' . $secret,
        false === strpos($text, $secret) && false === strpos($text, base64_encode($secret))
    );
}
$readers = [];
$web = dirname(__DIR__) . '/packages/web';
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$web/src", \FilesystemIterator::SKIP_DOTS)) as $file) {
    if ('php' === $file->getExtension()
        && preg_match('/\bRouteAuth::authSource\(/', (string)file_get_contents($file->getPathname()))
    ) {
        $readers[] = substr($file->getPathname(), strlen("$web/src/"));
    }
}
$same('only Audit reads the name', ['Audit/Audit.php'], $readers);
// RouteAuth decides access. It sets the name and hands it out, nothing more.
$code = preg_replace(
    [
        "/private static \\\$_authSource = '';/",
        "/self::\\\$_authSource = '[a-z-]*';/",
        '/public static function authSource\(\)\s*\{\s*return self::\$_authSource;\s*\}/'
    ],
    '',
    php_strip_whitespace("$web/src/Router/RouteAuth.php")
);
$t->check('RouteAuth never reads the name itself', '' !== $code && !preg_match('/\$_authSource|authSource\(/', $code));

$t->finish();
