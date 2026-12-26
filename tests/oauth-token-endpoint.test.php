<?php
/**
 * The OAuth 2.0 token endpoint, POST /fog/api/v1/oauth/token (ADR 0054).
 *
 * THE RISK. The route is an unauthenticated door to a credential. It must
 * issue only what a client was given, tell a caller nothing about which part
 * of a failed login was wrong, count failures itself (the router gives an
 * unauthenticated route no failed-credential limit), and speak the RFC 6749
 * error body that OAuth libraries parse. It must not exist on the unversioned
 * path, and it must not be a way to mint or widen a credential.
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), through the real
 * authentication. The independent clients (curl, Python requests) speak HTTP
 * to a bridge that runs the same php-cgi child (tests/lib/oauth-cgi-bridge.py).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/oauth-token-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP oauth token endpoint: FOG_TEST_DSN not set\n";
    exit(0);
}

// The classes the parent process names (OAuthToken::lifetime(), the APIToken
// prefix). The router itself runs in the php-cgi child, with its own loader.
require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$setting = $pdo->prepare('UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = ?');
$set = static function (array $values) use ($setting) {
    foreach ($values as $key => $value) {
        $setting->execute([(string)$value, $key]);
    }
};
// The settings the schema step ships, which wsafeSeed does not.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "('FOG_OAUTH_TOKEN_TTL', '', '3600', 'API System'), ('FOG_API_TOKEN_MAX_DAYS', '', '0', 'API System')"
);

// ---- The fixture: API-only users, one role each, and four clients.
const OC_URI = '/fog/api/v1/oauth/token';
const OC_FORM = 'application/x-www-form-urlencoded';
const OC_ID_A = 'fogc_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const OC_SECRET_A = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-aBcDe';
const OC_ID_ODD = 'fogc_odd00000000000000000000000000000';
// Spaces at both ends and every character form-urlencoding rewrites.
const OC_SECRET_ODD = ' edge+space:%&=/ ';
const OC_ID_WILD = 'fogc_wild0000000000000000000000000';
const OC_SECRET_WILD = 'wild-secret-value';
const OC_ID_NET = 'fogc_net00000000000000000000000000';
const OC_SECRET_NET = 'net-secret-value';
const OC_ID_NONE = 'fogc_none0000000000000000000000000';
const OC_SECRET_NONE = 'none-secret-value';

$pdo->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES "
    . "(20, 'machine', 'x', 1, 1), (21, 'empty', 'x', 1, 1), (22, 'person', 'x', 1, 0), (23, 'netbound', 'x', 1, 1)"
);
$pdo->exec(
    "INSERT INTO `roles` (`rID`, `rName`, `rAllowedNetworks`) VALUES "
    . "(20, 'machine-role', ''), (23, 'net-role', '203.0.113.0/24')"
);
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
    . "(20, 'host.*'), (20, 'image.view'), (20, 'user.edit'), (20, 'usergroup.edit'), (23, 'host.*')"
);
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (20, 20), (23, 23)");
$clientRow = $pdo->prepare(
    'INSERT INTO `oauthClients` (`ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`, `ocEnabled`) '
    . 'VALUES (?, ?, ?, ?, ?, 1)'
);
foreach (
    [
        [OC_ID_A, OC_SECRET_A, 20, 'a', '["host.edit","host.view","image.view"]'],
        [OC_ID_ODD, OC_SECRET_ODD, 20, 'odd', '["host.view"]'],
        [OC_ID_WILD, OC_SECRET_WILD, 20, 'wild', '["host.*"]'],
        [OC_ID_NET, OC_SECRET_NET, 23, 'net', '["host.view"]'],
        [OC_ID_NONE, OC_SECRET_NONE, 21, 'none', '["host.view"]']
    ] as $c
) {
    $clientRow->execute([$c[0], hash('sha256', $c[1]), $c[2], $c[3], $c[4]]);
}
$ocID = static function ($clientID) use ($pdo) {
    $s = $pdo->prepare('SELECT `ocID` FROM `oauthClients` WHERE `ocClientID` = ?');
    $s->execute([$clientID]);
    return (int)$s->fetchColumn();
};

// ---- Helpers.
$reset = static function () use ($pdo, $set) {
    $pdo->exec('DELETE FROM `apiRateLimits`');
    $set(
        [
            'FOG_API_ENABLED' => 1,
            'FOG_API_RATE_LIMIT_ENABLED' => 1,
            'FOG_API_RATE_LIMIT_PER_MINUTE' => 1200,
            'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => 1000,
            'FOG_API_AUTH_FAIL_LIMIT' => 20,
            'FOG_API_AUTH_FAIL_WINDOW' => 300,
            'FOG_API_TOKEN_MAX_DAYS' => 0,
            'FOG_OAUTH_TOKEN_TTL' => 3600
        ]
    );
};
$align = static function ($window, $need) {
    $left = $window - (time() % $window);
    if ($left < $need) {
        sleep($left + 1);
    }
};
$basic = static function ($id, $secret) {
    // RFC 6749 section 2.3.1: form-urlencode, then base64.
    return ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(urlencode($id) . ':' . urlencode($secret))];
};
$req = static function ($method, $uri, $body = '', array $env = [], $type = OC_FORM) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, ['CONTENT_TYPE' => $type] + $env, false);
};
$tok = static function ($body, array $env = [], $type = OC_FORM) use ($req) {
    return $req('POST', OC_URI, $body, $env, $type);
};
$json = static function ($r) {
    return (array)json_decode($r['body'], true);
};
$api = static function ($path, $token, $method = 'GET', $body = '') use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        $path,
        $body,
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
        false
    );
};
$audit = static function ($like) use ($count) {
    return $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` LIKE '$like'");
};
$rfc = static function ($r, $status, $code) use ($json) {
    $b = $json($r);
    return $status === $r['status']
        && 'application/json' === $r['type']
        && $code === ($b['error'] ?? '')
        && isset($b['error_description'])
        && 'no-store' === ($r['headers']['cache-control'] ?? '');
};
$grant = 'grant_type=client_credentials';

// ---------------------------------------------------------------------------
// Success: Basic, body credentials, the odd secret, and the token's row.
// ---------------------------------------------------------------------------
$reset();
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$b = $json($r);
$t->check('a Basic request answers 200', 200 === $r['status']);
$t->check('the answer is application/json', 'application/json' === $r['type']);
$t->check('the answer carries Cache-Control: no-store and Pragma: no-cache', 'no-store' === ($r['headers']['cache-control'] ?? '') && 'no-cache' === ($r['headers']['pragma'] ?? ''));
$t->check('the body is exactly access_token, token_type, expires_in, scope', ['access_token', 'expires_in', 'scope', 'token_type'] === (static function ($k) { sort($k); return $k; })(array_keys($b)));
$t->check('token_type is Bearer and expires_in is the setting', 'Bearer' === ($b['token_type'] ?? '') && 3600 === ($b['expires_in'] ?? 0));
$t->check('with no scope, the token gets all of the client\'s scopes', 'host.edit host.view image.view' === ($b['scope'] ?? ''));
$token = (string)($b['access_token'] ?? '');
$t->check('the access token has the fog_ prefix', 0 === strpos($token, 'fog_'));
$row = $pdo->query('SELECT * FROM `apiTokens` WHERE `atClientID` IS NOT NULL')->fetch(\PDO::FETCH_ASSOC);
$t->check('one apiTokens row was written, bound to the client and its user', $row && (int)$row['atClientID'] === $ocID(OC_ID_A) && 20 === (int)$row['atUserID']);
$t->check('...named oauth:<client_id>', 'oauth:' . OC_ID_A === ($row['atName'] ?? ''));
$t->check('...holding the SHA-256 hash and not the token', hash('sha256', $token) === ($row['atHash'] ?? '') && false === strpos(json_encode($row), $token));
$t->check('...with the granted scopes', '["host.edit","host.view","image.view"]' === ($row['atScopes'] ?? ''));
$expiresIn = strtotime((string)$row['atExpires'] . ' UTC') - time();
$t->check("...expiring one hour out in the storage zone (UTC), saw {$expiresIn}s", $expiresIn > 3590 && $expiresIn <= 3600);
$t->check('the client\'s last-used time was set', null !== $pdo->query('SELECT `ocLastUsed` FROM `oauthClients` WHERE `ocID` = ' . $ocID(OC_ID_A))->fetchColumn());
$t->check('the token is not in the audit log', 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alText` LIKE '%" . $token . "%'"));
$t->check('the secret is not in the audit log', 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alText` LIKE '%" . OC_SECRET_A . "%'"));
$t->check('one issued audit row names the client', 1 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.issued' AND `alSubjectLabel` = '" . OC_ID_A . "'"));

$r2 = $api('/fog/api/v1/host', $token);
$t->check('the access token calls an API route in its scope', 200 === $r2['status']);
$r2 = $api('/fog/api/v1/snapin', $token);
$t->check('...and is refused one outside it (403)', 403 === $r2['status']);

$r = $tok($grant . '&client_id=' . urlencode(OC_ID_A) . '&client_secret=' . urlencode(OC_SECRET_A));
$t->check('credentials in the body answer 200', 200 === $r['status'] && 0 === strpos((string)($json($r)['access_token'] ?? ''), 'fog_'));
$r = $tok($grant, $basic(OC_ID_ODD, OC_SECRET_ODD));
$t->check('a secret with every encoded character, sent as Basic, is decoded after base64 (2.3.1)', 200 === $r['status']);
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_ODD) . '&client_secret=' . urlencode(OC_SECRET_ODD));
$t->check('a secret with edge spaces, sent in the body, arrives untrimmed (rawRequestParam)', 200 === $r['status']);
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_ODD) . '&client_secret=' . urlencode(trim(OC_SECRET_ODD)));
$t->check('...and the trimmed spelling is a different secret', 401 !== $r['status'] && 400 === $r['status'] && 'invalid_client' === ($json($r)['error'] ?? ''));

// ---------------------------------------------------------------------------
// Scope: a subset, outside the list, wildcard, a scope the user lost.
// ---------------------------------------------------------------------------
$reset();
$r = $tok($grant . '&scope=host.view', $basic(OC_ID_A, OC_SECRET_A));
$t->check('a subset of the client\'s scopes is granted and reported', 200 === $r['status'] && 'host.view' === ($json($r)['scope'] ?? ''));
$sub = (string)($json($r)['access_token'] ?? '');
$t->check('...and the token holds only that scope', 200 === $api('/fog/api/v1/host', $sub)['status'] && 403 === $api('/fog/api/v1/image', $sub)['status']);
$r = $tok($grant . '&scope=' . urlencode('host.view image.view host.edit'), $basic(OC_ID_A, OC_SECRET_A));
$t->check('the scope list is space-separated (3.3)', 200 === $r['status'] && 'host.edit host.view image.view' === ($json($r)['scope'] ?? ''));
$r = $tok($grant . '&scope=snapin.view', $basic(OC_ID_A, OC_SECRET_A));
$t->check('a scope outside the client\'s list is invalid_scope', $rfc($r, 400, 'invalid_scope'));
$r = $tok($grant . '&scope=' . urlencode('host.view snapin.view'), $basic(OC_ID_A, OC_SECRET_A));
$t->check('one scope outside the list refuses the whole request', $rfc($r, 400, 'invalid_scope'));
$r = $tok($grant . '&scope=*', $basic(OC_ID_A, OC_SECRET_A));
$t->check('"*" is outside every client\'s list', $rfc($r, 400, 'invalid_scope'));
$r = $tok($grant . '&scope=host.view', $basic(OC_ID_WILD, OC_SECRET_WILD));
$t->check('a scope under the client\'s wildcard is granted', 200 === $r['status'] && 'host.view' === ($json($r)['scope'] ?? ''));
$t->check('a failed scope request is audited and counts nothing against the client', 0 === $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'"));
$r = $tok($grant, $basic(OC_ID_NONE, OC_SECRET_NONE));
$t->check('a client whose user holds none of its scopes is invalid_scope', $rfc($r, 400, 'invalid_scope'));
// A scope the user lost is dropped and the answer names what was granted.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 20 AND `rpName` = 'image.view'");
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('a scope the bound user no longer holds is dropped, and scope names the rest', 200 === $r['status'] && 'host.edit host.view' === ($json($r)['scope'] ?? ''));
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (20, 'image.view')");

// ---------------------------------------------------------------------------
// Request format: invalid_request, unsupported_grant_type. None counts.
// ---------------------------------------------------------------------------
$reset();
$auth = $basic(OC_ID_A, OC_SECRET_A);
$cases = [
    'Basic plus a body client_id for another client' => [$tok($grant . '&client_id=' . OC_ID_WILD, $auth), 'invalid_request'],
    'Basic plus a body secret' => [$tok($grant . '&client_secret=x', $auth), 'invalid_request'],
    'Basic plus a body secret that equals the Basic one' => [$tok($grant . '&client_secret=' . urlencode(OC_SECRET_A), $auth), 'invalid_request'],
    'a client.secret in the query string (PHP names it client_secret)' => [$req('POST', OC_URI . '?client.secret=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a "client secret" in the query string (a space is mangled too)' => [$req('POST', OC_URI . '?client%20secret=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a client[secret in the query string (an open bracket with no close is mangled to _)' => [$req('POST', OC_URI . '?client%5Bsecret=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a " client_secret" in the query string (a leading space is dropped)' => [$req('POST', OC_URI . '?%20client_secret=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a client_secret[] in the query string (PHP reads it as client_secret)' => [$req('POST', OC_URI . '?client_secret%5B%5D=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a client_secret%00x in the query string (PHP cuts the name at the NUL)' => [$req('POST', OC_URI . '?client_secret%00x=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a client.id in the query string' => [$req('POST', OC_URI . '?client.id=' . OC_ID_A, $grant, $auth), 'invalid_request'],
    'client_secret and client.secret in the body (one name to PHP)' => [$tok($grant . '&client_id=' . OC_ID_A . '&client_secret=a&client.secret=b'), 'invalid_request'],
    'client_id and "client id" in the body' => [$tok($grant . '&client_id=a&client%20id=a'), 'invalid_request'],
    'Basic plus a body client.secret' => [$tok($grant . '&client.secret=x', $auth), 'invalid_request'],
    'an empty grant_type is omitted' => [$tok('grant_type=', $auth), 'invalid_request'],
    'a duplicated grant_type' => [$tok($grant . '&' . $grant, $auth), 'invalid_request'],
    'a duplicated scope' => [$tok($grant . '&scope=host.view&scope=host.view', $auth), 'invalid_request'],
    'a duplicated client_id' => [$tok($grant . '&client_id=a&client_id=a'), 'invalid_request'],
    'a client_secret in the query string' => [$req('POST', OC_URI . '?client_secret=' . urlencode(OC_SECRET_A), $grant, $auth), 'invalid_request'],
    'a client_id in the query string' => [$req('POST', OC_URI . '?client_id=' . OC_ID_A, $grant, $auth), 'invalid_request'],
    'a JSON body' => [$tok('{"grant_type":"client_credentials"}', $auth, 'application/json'), 'invalid_request'],
    'no content type' => [$tok($grant, $auth, ''), 'invalid_request'],
    'a missing grant_type' => [$tok('scope=host.view', $auth), 'invalid_request'],
    'the password grant' => [$tok('grant_type=password&username=a&password=b', $auth), 'unsupported_grant_type'],
    'the authorization_code grant' => [$tok('grant_type=authorization_code&code=x', $auth), 'unsupported_grant_type'],
    'the refresh_token grant' => [$tok('grant_type=refresh_token&refresh_token=x', $auth), 'unsupported_grant_type'],
];
foreach ($cases as $label => $case) {
    $t->check("$label answers $case[1] as an RFC body", $rfc($case[0], 400, $case[1]));
}
$t->check('a body that is too large is invalid_request', $rfc($tok($grant . '&pad=' . str_repeat('x', 9000), $auth), 400, 'invalid_request'));
$t->check('a form content type with a charset is accepted', 200 === $tok($grant, $auth, 'application/x-www-form-urlencoded; charset=UTF-8')['status']);
$t->check('none of those counted as a failed sign-in', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'"));
// R3: a body client_id equal to the Basic id is not "both methods".
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_A), $auth);
$t->check('Basic plus a body client_id equal to the Basic id is accepted (R3)', 200 === $r['status'] && 0 === strpos((string)($json($r)['access_token'] ?? ''), 'fog_'));
// R1 (RFC 6749 section 3.2): an empty parameter is omitted.
$r = $tok($grant . '&client_id=', $auth);
$t->check('Basic plus an empty client_id is not "both methods" (R1)', 200 === $r['status']);
$r = $tok($grant . '&client_secret=', $auth);
$t->check('Basic plus an empty client_secret is not "both methods" (R1)', 200 === $r['status']);
$r = $tok($grant . '&scope=', $auth);
$t->check('an empty scope is omitted, so the token gets all of the client\'s scopes (R1)', 200 === $r['status'] && 'host.edit host.view image.view' === ($json($r)['scope'] ?? ''));
$r = $tok($grant . '&scope=&scope=host.view', $auth);
$t->check('an empty scope beside a real one is not a duplicate (R1)', 200 === $r['status'] && 'host.view' === ($json($r)['scope'] ?? ''));
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_A) . '&client_secret=');
$t->check('an empty client_secret in the body is no secret: invalid_client (R1)', $rfc($r, 400, 'invalid_client'));
// R2: client.secret in a body with no client_secret is read as the secret, the
// same name PHP gives it, and the answer is the same as client_secret would be.
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_A) . '&client.secret=' . urlencode(OC_SECRET_A));
$t->check('a body client.secret is the client_secret parameter (R2)', 200 === $r['status']);
$r = $tok($grant . '&client_id=' . urlencode(OC_ID_A) . '&client_secret%5B%5D=' . urlencode(OC_SECRET_A));
$t->check('an array-style client_secret[] in the body is malformed: invalid_request (R2)', $rfc($r, 400, 'invalid_request'));
$pdo->exec('DELETE FROM `apiRateLimits`');

// ---------------------------------------------------------------------------
// invalid_client: the same answer for every cause, 401 only for Basic.
// ---------------------------------------------------------------------------
$reset();
$wrongBasic = $tok($grant, $basic(OC_ID_A, 'wrong'));
$t->check('a wrong secret by Basic answers 401 invalid_client', $rfc($wrongBasic, 401, 'invalid_client'));
$t->check('...with WWW-Authenticate: Basic realm="fog"', 'Basic realm="fog"' === ($wrongBasic['headers']['www-authenticate'] ?? ''));
$wrongBody = $tok($grant . '&client_id=' . OC_ID_A . '&client_secret=wrong');
$t->check('a wrong secret in the body answers 400 invalid_client', $rfc($wrongBody, 400, 'invalid_client'));
$t->check('...with no WWW-Authenticate', !isset($wrongBody['headers']['www-authenticate']));
$bearerHdr = $tok($grant . '&client_id=' . OC_ID_A . '&client_secret=wrong', ['HTTP_AUTHORIZATION' => 'Bearer something']);
$t->check('a Bearer header does not make it a 401', $rfc($bearerHdr, 400, 'invalid_client') && !isset($bearerHdr['headers']['www-authenticate']));
$none = $tok($grant);
$t->check('no credentials at all is 400 invalid_client', $rfc($none, 400, 'invalid_client'));
$t->check('a Basic header that does not decode is 401 invalid_client', $rfc($tok($grant, ['HTTP_AUTHORIZATION' => 'Basic !!!not-base64!!!']), 401, 'invalid_client'));
$t->check('a Basic header with no colon is 401 invalid_client', $rfc($tok($grant, ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('nocolon')]), 401, 'invalid_client'));

$unknown = $tok($grant, $basic('fogc_doesnotexist', OC_SECRET_A));
$pdo->exec('UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocClientID` = \'' . OC_ID_WILD . "'");
$disabled = $tok($grant, $basic(OC_ID_WILD, OC_SECRET_WILD));
$pdo->exec('UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocClientID` = \'' . OC_ID_WILD . "'");
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 20');
$notApiOnly = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 20');
$wrong = $tok($grant, $basic(OC_ID_A, 'wrong'));
$sameAnswer = static function ($x, $y) {
    return $x['status'] === $y['status'] && $x['body'] === $y['body']
        && ($x['headers']['www-authenticate'] ?? '') === ($y['headers']['www-authenticate'] ?? '')
        && ($x['headers']['content-type'] ?? '') === ($y['headers']['content-type'] ?? '');
};
$t->check('an unknown id and a wrong secret get the same answer, byte for byte', $sameAnswer($unknown, $wrong));
$t->check('a disabled client gets that same answer', $sameAnswer($disabled, $wrong));
$t->check('a bound user who is no longer API-only gets that same answer', $sameAnswer($notApiOnly, $wrong));
$t->check('...and it is invalid_client', $rfc($unknown, 401, 'invalid_client'));
$t->check('a client with the right secret and a good state still works afterward', 200 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);

// The presented id of an unknown client, and every secret, stay out of the log.
$t->check('an unknown presented id is not written to the audit log', 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alText` LIKE '%doesnotexist%' OR `alSubjectLabel` LIKE '%doesnotexist%'"));
$t->check('no secret is in the audit log', 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alText` LIKE '%wrong%' OR `alText` LIKE '%" . OC_SECRET_A . "%'"));
$t->check('the limiter table holds a hash prefix, never an id or a secret', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '%fogc_%' OR `rlKey` LIKE '%wrong%'"));
$t->check('invalid_client refusals wrote a refused audit row (deduplicated per address, reason and minute, D7)', 1 <= $audit('oauth.token.refused'));

// D7 audit dedupe (scorecard row 48): one refusal row per address, reason and
// minute, counted in apiRateLimits; the next window's row carries the count.
$refusedRows = static function ($like = '%') use ($count) {
    return $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.refused' AND `alText` LIKE '$like'");
};
// The a:% buckets are the dedupe state. Earlier cases refused from the same
// address in this same minute, so each case that counts rows starts clean.
$pdo->exec("DELETE FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%'");
$ipA = ['REMOTE_ADDR' => '198.51.100.1'];
$ipB = ['REMOTE_ADDR' => '198.51.100.2'];
$dedupeBase = $refusedRows('%error=unsupported_grant_type%');
// Earlier cases refuse too, and one that crosses a minute writes its own
// suppressed=<n> row. Count only the rows this case adds.
$suppressedBase = $refusedRows('%suppressed=%');
$carryBase = $refusedRows('%error=unsupported_grant_type suppressed=4%');
// The five requests must not straddle a minute: a new window writes a row.
$align(60, 30);
for ($i = 0; $i < 5; $i++) {
    $tok('grant_type=password', $basic(OC_ID_A, OC_SECRET_A) + $ipA);
}
$t->check('(a) five bad requests from one address in one minute write one row', $dedupeBase + 1 === $refusedRows('%error=unsupported_grant_type%'));
$t->check('...and the row has no suppressed count yet', $suppressedBase === $refusedRows('%suppressed=%'));
$t->check('(b) a second address in the same minute writes its own row', $tok('grant_type=password', $basic(OC_ID_A, OC_SECRET_A) + $ipB)['status'] >= 400 && $dedupeBase + 2 === $refusedRows('%error=unsupported_grant_type%'));
$t->check('the store key holds no client id or secret', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%' AND (`rlKey` LIKE '%fogc_%' OR `rlKey` LIKE '%unsupported%')"));
// Move the first address's window back one minute: the next request is the
// first of a new window and carries the four it did not write.
// The key ends in the 10-digit window start, so the key moves with the window
// (the rlKey assignment runs first and reads the old rlWindow).
$pdo->exec("UPDATE `apiRateLimits` SET `rlKey` = CONCAT(LEFT(`rlKey`, CHAR_LENGTH(`rlKey`) - 10), `rlWindow` - 60), `rlWindow` = `rlWindow` - 60 WHERE `rlKey` LIKE 'a:198.51.100.1:%'");
$tok('grant_type=password', $basic(OC_ID_A, OC_SECRET_A) + $ipA);
$t->check('(a) the next window writes a row carrying suppressed=4', $dedupeBase + 3 === $refusedRows('%error=unsupported_grant_type%') && $carryBase + 1 === $refusedRows('%error=unsupported_grant_type suppressed=4%'));

// The key holds the client's row id: two real clients refused for the same
// reason from one address in one minute are two rows.
$align(60, 30);
$pdo->exec("DELETE FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%'");
$ipC = ['REMOTE_ADDR' => '198.51.100.3'];
$scopeRows = static function ($clientID) use ($count) {
    return $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.refused' AND `alSubjectLabel` = '" . $clientID . "' AND `alText` LIKE '%error=invalid_scope%'");
};
$scopeA = $scopeRows(OC_ID_A);
$scopeWild = $scopeRows(OC_ID_WILD);
$tok($grant . '&scope=user.edit', $basic(OC_ID_A, OC_SECRET_A) + $ipC);
$tok($grant . '&scope=user.edit', $basic(OC_ID_WILD, OC_SECRET_WILD) + $ipC);
$tok($grant . '&scope=user.edit', $basic(OC_ID_A, OC_SECRET_A) + $ipC);
$t->check(
    'two different clients refused from one address in one minute write two rows',
    $scopeA + 1 === $scopeRows(OC_ID_A) && $scopeWild + 1 === $scopeRows(OC_ID_WILD)
);

// Dedupe touches neither the buckets nor the answer: the second refusal of a
// key (no row) moves the counters by what the first (a row) moved them, and
// answers the same status, body and Retry-After.
$align(60, 30);
$pdo->exec("DELETE FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%'");
$ipD = ['REMOTE_ADDR' => '198.51.100.4'];
$buckets = static function () use ($count) {
    return $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE 'i:%' OR `rlKey` LIKE 'f:%' OR `rlKey` LIKE 'p:%'");
};
$snapshot = static function () use ($pdo) {
    return $pdo->query('SELECT `rlKey`, `rlCount` FROM `apiRateLimits`')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$delta = static function (array $from, array $to) {
    $out = [];
    foreach ($to as $key => $n) {
        if ((int)$n !== (int)($from[$key] ?? 0)) {
            $out[$key] = (int)$n - (int)($from[$key] ?? 0);
        }
    }

    return $out;
};
$rowsBefore = $refusedRows('%error=invalid_client%');
$s0 = $buckets();
$m0 = $snapshot();
$first = $tok($grant, $basic(OC_ID_A, 'dedupe-wrong') + $ipD);
$s1 = $buckets();
$m1 = $snapshot();
$second = $tok($grant, $basic(OC_ID_A, 'dedupe-wrong') + $ipD);
$s2 = $buckets();
$m2 = $snapshot();
$t->check('the first refusal wrote a row and the second did not', $rowsBefore + 1 === $refusedRows('%error=invalid_client%'));
$t->check('a deduplicated refusal moves i:, f: and p: counts as the first did', $s1 > $s0 && $s1 - $s0 === $s2 - $s1);
// Beyond the first request's i:/f:/p: deltas, the deduplicated request adds or
// changes only a: rows.
$d1 = $delta($m0, $m1);
$d2 = $delta($m1, $m2);
$notAudit = static function (array $d) {
    return array_filter($d, static function ($k) {
        return 0 !== strpos($k, 'a:');
    }, ARRAY_FILTER_USE_KEY);
};
$t->check(
    'the deduplicated request changes only the rows the first one changed (same deltas) plus a: rows',
    $notAudit($d1) === $notAudit($d2) && [] !== $notAudit($d2)
    && [] === array_filter(array_keys($notAudit($d2)), static function ($k) {
        return 1 !== preg_match('/^[ifp]:/', $k);
    })
);
$t->check(
    'a deduplicated refusal answers the same status, body and Retry-After',
    $first['status'] === $second['status'] && $first['body'] === $second['body']
    && ($first['headers']['retry-after'] ?? '') === ($second['headers']['retry-after'] ?? '')
);

// ---------------------------------------------------------------------------
// Methods and paths: 405 problem document, 404 unversioned, the API switch.
// ---------------------------------------------------------------------------
$reset();
foreach (['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'DELETE'] as $method) {
    $r = $req($method, OC_URI, in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? '' : $grant, $basic(OC_ID_A, OC_SECRET_A));
    $t->check("$method answers 405 as a problem document with Allow: POST", 405 === $r['status'] && 'application/problem+json' === $r['type'] && 'POST' === ($r['headers']['allow'] ?? '') && 'no-store' === ($r['headers']['cache-control'] ?? ''));
}
$r = $req('GET', OC_URI);
$t->check('a GET with no credentials is still 405, not 401', 405 === $r['status']);
$before = $count('SELECT COUNT(*) FROM `apiTokens`');
foreach (['POST', 'GET', 'DELETE'] as $method) {
    $r = $req($method, '/fog/oauth/token', $grant, $basic(OC_ID_A, OC_SECRET_A));
    $t->check("the unversioned /fog/oauth/token answers 404 to $method", 404 === $r['status']);
}
$r = $req('POST', '/fog/oauth/token', $grant);
$t->check('...and 404 with no credentials, not 401', 404 === $r['status']);
$t->check('...and issued nothing', $before === $count('SELECT COUNT(*) FROM `apiTokens`'));
$r = $req('POST', '/fog/oauth/token/', $grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('a trailing slash on the unversioned path /fog/oauth/token/ is still 404', 404 === $r['status'] && $before === $count('SELECT COUNT(*) FROM `apiTokens`'));
$set(['FOG_API_ENABLED' => 0]);
$before = $count('SELECT COUNT(*) FROM `apiTokens`');
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('FOG_API_ENABLED off is obeyed: no token is issued', 200 !== $r['status'] && $before === $count('SELECT COUNT(*) FROM `apiTokens`'));
$set(['FOG_API_ENABLED' => 1]);

// ---------------------------------------------------------------------------
// D7: the failed-credential limit, the allowed networks, the audit.
// ---------------------------------------------------------------------------
$reset();
$align(300, 90);
$codes = [];
for ($i = 1; $i <= 20; $i++) {
    $codes[] = $tok($grant, $basic(OC_ID_A, 'bad' . $i))['status'];
}
$t->check('twenty bad secrets answer 401 each', [401] === array_values(array_unique($codes)) && 20 === count($codes));
$r21 = $tok($grant, $basic(OC_ID_A, 'bad21'));
$t->check('the 21st bad secret answers 429', 429 === $r21['status']);
$t->check('...as a problem document, rate_limit.auth_failures, with Retry-After', 'application/problem+json' === $r21['type'] && 'rate_limit.auth_failures' === ($json($r21)['code'] ?? '') && isset($r21['headers']['retry-after']));
$t->check('...and no-store', 'no-store' === ($r21['headers']['cache-control'] ?? ''));
// Clear the dedupe state (a:%): the twenty bad secrets above left a row for
// this address in this minute, and U1 counts the first 429 row.
$pdo->exec("DELETE FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%'");
$refusedBefore = $audit('oauth.token.refused');
$failCountBefore = $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'");
$good = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('after that, the CORRECT secret is refused too (429)', 429 === $good['status'] && !isset($json($good)['access_token']));
$t->check('...and it never reached authenticate(): no further failed-sign-in count', $failCountBefore === $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'"));
// U1: the 429 is audited, with the client id.
$t->check('...but the 429 wrote one refused audit row naming the client (U1)', $refusedBefore + 1 === $audit('oauth.token.refused') && 1 <= $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.refused' AND `alSubjectLabel` = '" . OC_ID_A . "' AND `alText` LIKE '%rate_limit.auth_failures%' AND `alText` LIKE '%client_id=" . OC_ID_A . "%'"));
// A repeated failed-credential 429 from one address is still one row.
$tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('a repeated failed-credential 429 from one address writes one row', $refusedBefore + 1 === $audit('oauth.token.refused'));
for ($i = 0; $i < 20; $i++) {
    $tok($grant, $basic('fogc_neverseen', 'x' . $i));
}
// Same reason: clear the state the loop above left before counting one row.
$pdo->exec("DELETE FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:%'");
$mark = $audit('oauth.token.refused');
$t->check('a 429 for an id that matches no client is audited without that id (U1)', 429 === $tok($grant, $basic('fogc_neverseen', 'x'))['status'] && $mark + 1 === $audit('oauth.token.refused') && 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alText` LIKE '%neverseen%' OR `alSubjectLabel` LIKE '%neverseen%'"));
$goodBody = $tok($grant . '&client_id=' . OC_ID_A . '&client_secret=' . urlencode(OC_SECRET_A));
$t->check('...also when it is sent in the body (one bucket per address and client)', 429 === $goodBody['status']);
$other = $tok($grant, $basic(OC_ID_WILD, OC_SECRET_WILD));
$t->check('another client from the same address is not locked out', 200 === $other['status']);
$otherIp = $tok($grant, $basic(OC_ID_A, OC_SECRET_A) + ['REMOTE_ADDR' => '192.0.2.77']);
$t->check('the same client from another address is not locked out', 200 === $otherIp['status']);
// invalid_request never counts, however many.
$reset();
for ($i = 0; $i < 25; $i++) {
    $tok($grant . '&' . $grant, $basic(OC_ID_A, OC_SECRET_A));
}
$t->check('twenty-five invalid_request answers count nothing and lock nothing', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'") && 200 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);

// The allowed-networks check at issue.
$reset();
$r = $tok($grant, $basic(OC_ID_NET, OC_SECRET_NET));
$t->check('a network the bound user\'s role refuses answers invalid_client at issue, with the right secret', $rfc($r, 401, 'invalid_client'));
$t->check('...the same answer as a wrong secret', $sameAnswer($r, $tok($grant, $basic(OC_ID_A, 'wrong'))));
$t->check('...and it issued nothing', 0 === $count('SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = ' . $ocID(OC_ID_NET)));
$t->check('...and counted as a failed sign-in', 1 <= $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'"));
$r = $tok($grant, $basic(OC_ID_NET, OC_SECRET_NET) + ['REMOTE_ADDR' => '203.0.113.5']);
$t->check('from an allowed network the same client gets a token', 200 === $r['status']);

// One audit row per request, never with a secret.
$reset();
$beforeRows = $count('SELECT COUNT(*) FROM `auditLog` WHERE `alType` LIKE \'oauth.token.%\'');
$tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$tok($grant, $basic(OC_ID_A, 'wrong'));
$tok($grant . '&scope=snapin.view', $basic(OC_ID_A, OC_SECRET_A));
$tok($grant . '&' . $grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('four requests wrote four audit rows', 4 === $count('SELECT COUNT(*) FROM `auditLog` WHERE `alType` LIKE \'oauth.token.%\'') - $beforeRows);

// ---------------------------------------------------------------------------
// D5: TTL, the live-token cap, the cleanup.
// ---------------------------------------------------------------------------
$reset();
$t->check('lifetime() takes the setting when there is no limit', 3600 === \FOG\Router\OAuthToken::lifetime(3600, null, 1000));
$t->check('lifetime() clamps to the limit when it is nearer', 500 === \FOG\Router\OAuthToken::lifetime(3600, date('Y-m-d H:i:s', 1500), 1000));
$t->check('lifetime() under 60 is what the caller refuses', \FOG\Router\OAuthToken::lifetime(3600, date('Y-m-d H:i:s', 1030), 1000) < \FOG\Items\OAuthClient::MIN_TTL);
$set(['FOG_OAUTH_TOKEN_TTL' => 120]);
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('the setting sets expires_in', 120 === ($json($r)['expires_in'] ?? 0));
$set(['FOG_OAUTH_TOKEN_TTL' => 5]);
$t->check('a setting under 60 is held to 60 in code', 60 === ($json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)))['expires_in'] ?? 0));
$set(['FOG_OAUTH_TOKEN_TTL' => 999999]);
$t->check('a setting over 86400 is held to 86400 in code', 86400 === ($json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)))['expires_in'] ?? 0));
$set(['FOG_OAUTH_TOKEN_TTL' => 'many']);
$t->check('a setting that is not a number reads as 3600', 3600 === ($json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)))['expires_in'] ?? 0));
$set(['FOG_OAUTH_TOKEN_TTL' => 86400, 'FOG_API_TOKEN_MAX_DAYS' => 1]);
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$b = $json($r);
$t->check('FOG_API_TOKEN_MAX_DAYS caps the lifetime: expires_in never passes the limit', 200 === $r['status'] && ($b['expires_in'] ?? 0) <= 86400 && ($b['expires_in'] ?? 0) >= 86300);
$set(['FOG_OAUTH_TOKEN_TTL' => 3600, 'FOG_API_TOKEN_MAX_DAYS' => 0]);

// The cap. Rows are written with the server's own clock in the storage zone,
// taken from a real answer so a zone mismatch fails here and not later.
$pdo->exec('DELETE FROM `apiTokens`');
$probe = $json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)));
$issued = $pdo->query('SELECT `atExpires` FROM `apiTokens`')->fetchColumn();
$nowStorage = strtotime($issued . ' UTC') - (int)$probe['expires_in'];
$t->check('the storage zone is UTC, so the fixture clock is the server\'s', abs($nowStorage - time()) < 10);
$pdo->exec('DELETE FROM `apiTokens`');
$cid = $ocID(OC_ID_A);
$ins = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atExpires`, `atClientID`) VALUES (20, ?, ?, ?, \'["host.view"]\', ?, ?)');
$n = 0;
$row = static function ($enabled, $expires, $client) use ($ins, &$n) {
    $n++;
    $ins->execute(['oauth:fill' . $n, hash('sha256', 'fill' . $n), $enabled, $expires, $client]);
};
$soonest = $nowStorage + 900;
for ($i = 0; $i < 100; $i++) {
    $row(1, gmdate('Y-m-d H:i:s', $soonest + $i * 10), $cid);
}
// Rows that are NOT live: expired, disabled. They must not count.
for ($i = 0; $i < 5; $i++) {
    $row(1, gmdate('Y-m-d H:i:s', $nowStorage - 3600), $cid);
    $row(0, gmdate('Y-m-d H:i:s', $nowStorage + 3600), $cid);
}
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('the 101st live token answers 429', 429 === $r['status']);
$t->check('...as a problem document', 'application/problem+json' === $r['type'] && 'rate_limit.exceeded' === ($json($r)['code'] ?? ''));
$ra = (int)($r['headers']['retry-after'] ?? 0);
$t->check("...with Retry-After set to the soonest live expiry (about 900s), saw {$ra}", $ra >= 880 && $ra <= 905);
$t->check('...and no-store', 'no-store' === ($r['headers']['cache-control'] ?? ''));
$t->check('...and issued nothing', 0 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $cid AND `atName` NOT LIKE 'oauth:fill%'"));
$t->check('another client is not affected by the cap', 200 === $tok($grant, $basic(OC_ID_WILD, OC_SECRET_WILD))['status']);
$pdo->exec("DELETE FROM `apiTokens` WHERE `atName` = 'oauth:fill1'");
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('with one live token fewer, the request is issued (the 100th)', 200 === $r['status']);
$t->check('...and the next one is refused again', 429 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);
$t->check('the cap is not counted as a failed sign-in', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'"));

// The cleanup.
$pdo->exec('DELETE FROM `apiTokens`');
$n = 0;
for ($i = 0; $i < 105; $i++) {
    $row(1, gmdate('Y-m-d H:i:s', $nowStorage - 2 * 86400 - $i), $cid);
}
$row(1, gmdate('Y-m-d H:i:s', $nowStorage - 3600), $cid);
$minted = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atExpires`) VALUES (20, ?, ?, 1, ?)');
$minted->execute(['minted-old', hash('sha256', 'minted-old'), gmdate('Y-m-d H:i:s', $nowStorage - 5 * 86400)]);
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('an issue with old expired tokens behind it still answers 200', 200 === $r['status']);
$t->check('the cleanup deleted one batch of 100 of the 105 old client tokens', 5 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL AND `atExpires` < '" . gmdate('Y-m-d H:i:s', $nowStorage - 86400) . "'"));
$t->check('a client token that expired under a day ago stays', 1 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL AND `atExpires` > '" . gmdate('Y-m-d H:i:s', $nowStorage - 7200) . "' AND `atExpires` < '" . gmdate('Y-m-d H:i:s', $nowStorage) . "'"));
$t->check('a token a person minted is never touched', 1 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atName` = 'minted-old'"));
$t->check('the token just issued is never touched', 1 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atHash` = '" . hash('sha256', (string)($json($r)['access_token'] ?? '')) . "'"));
$pdo->exec("CREATE TRIGGER `oc_no_delete` BEFORE DELETE ON `apiTokens` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'");
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$t->check('a cleanup that fails never fails the issue', 200 === $r['status'] && 0 === strpos((string)($json($r)['access_token'] ?? ''), 'fog_'));
$pdo->exec('DROP TRIGGER `oc_no_delete`');

// R4: the 5xx path. A BEFORE INSERT trigger on apiTokens makes the issue fail
// after the client authenticated: the answer is a Problem 500, no-store, and
// not an RFC error object.
$reset();
$pdo->exec('DELETE FROM `apiTokens`');
$pdo->exec("CREATE TRIGGER `oc_no_insert` BEFORE INSERT ON `apiTokens` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'");
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
$pdo->exec('DROP TRIGGER `oc_no_insert`');
$b = $json($r);
$t->check('a token insert that fails answers 500', 500 === $r['status']);
$t->check('...as application/problem+json', 'application/problem+json' === $r['type']);
$t->check('...with Cache-Control: no-store', 'no-store' === ($r['headers']['cache-control'] ?? ''));
$t->check('...and no RFC error object: no error_description and no RFC error code', !isset($b['error_description']) && !in_array($b['error'] ?? '', ['invalid_request', 'invalid_client', 'invalid_grant', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope', 'server_error'], true) && 'server.internal' === ($b['code'] ?? ''));
$t->check('...and the body holds no database text', false === strpos($r['body'], 'forced'));
$t->check('...and one refused audit row says server_error', 1 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.refused' AND `alText` LIKE '%error=server_error%'"));
$t->check('...and nothing was issued', 0 === $count('SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL'));
$t->check('the next request, trigger gone, is issued', 200 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);

// A FOG_API_TOKEN_MAX_DAYS that cannot be read is not "no limit" (#3909).
// The same refusal is written once a minute, so forget the one above.
$reset();
$tokens = $count('SELECT COUNT(*) FROM `apiTokens`');
$refused = "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauth.token.refused' AND `alText` LIKE '%error=server_error%'";
$refusals = $count($refused);
wsafeBreakSetting($pdo, 'FOG_API_TOKEN_MAX_DAYS');
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A));
wsafeMendSettings($pdo);
$t->check('a failed read of FOG_API_TOKEN_MAX_DAYS is a 500 with an error', 500 === $r['status'] && '' !== (string)($json($r)['error'] ?? ''));
$t->check('...the error log has the cause', false !== strpos($r['log'], 'FOG_API_TOKEN_MAX_DAYS could not be read'));
$t->check('...no token is stored', $tokens === $count('SELECT COUNT(*) FROM `apiTokens`'));
$t->check('...and the refusal is in the audit log', $refusals + 1 === $count($refused));

// A2: a rotate or a disable that commits between authenticate() and the
// issue. The child runs the rival UPDATE just before the lock on the client
// row, so the secret that authenticated is no longer the stored one. This
// proves the re-read and the refusal. The serialization of two real
// connections rests on InnoDB's row lock and is not exercised here.
$reset();
$pdo->exec('DELETE FROM `apiTokens`');
$rival = static function ($sql) {
    return ['SNAP_RACE_MATCH' => '/FOR UPDATE/', 'SNAP_RACE_SQL' => $sql];
};
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A) + $rival("UPDATE `oauthClients` SET `ocSecretHash` = '" . hash('sha256', 'rotated-between') . "' WHERE `ocClientID` = '" . OC_ID_A . "'"));
$t->check('a rotate between authenticate and issue answers invalid_client (A2)', $rfc($r, 401, 'invalid_client'));
$t->check('...and issued no token', 0 === $count('SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL'));
$t->check('...and the answer is the same as a wrong secret, byte for byte', $sameAnswer($r, $tok($grant, $basic(OC_ID_A, 'wrong'))));
$pdo->exec("UPDATE `oauthClients` SET `ocSecretHash` = '" . hash('sha256', OC_SECRET_A) . "' WHERE `ocClientID` = '" . OC_ID_A . "'");
$r = $tok($grant, $basic(OC_ID_A, OC_SECRET_A) + $rival("UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocClientID` = '" . OC_ID_A . "'"));
$t->check('a disable between authenticate and issue answers invalid_client (A2)', $rfc($r, 401, 'invalid_client') && 0 === $count('SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL'));
$pdo->exec("UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocClientID` = '" . OC_ID_A . "'");
$t->check('with no rival write the same request is issued', 200 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);

// ---------------------------------------------------------------------------
// D3 at request time: a client token never writes the credential routes.
// ---------------------------------------------------------------------------
$reset();
$pdo->exec('DELETE FROM `apiTokens`');
$token = (string)$json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)))['access_token'];
$t->check('a client token with its scopes can read hosts', 200 === $api('/fog/api/v1/host', $token)['status']);
// The scope list edited by hand to '*': narrowing is gone, the flag is not.
$pdo->exec('UPDATE `apiTokens` SET `atScopes` = \'["*"]\' WHERE `atHash` = \'' . hash('sha256', $token) . "'");
$put = $api('/fog/api/v1/user/22', $token, 'PUT', '{"description":"x"}');
$t->check('a client token with a hand-edited scope of * is refused a user write (403)', 403 === $put['status']);
$t->check('...also a user group write', 403 === $api('/fog/api/v1/usergroup/1', $token, 'PUT', '{"name":"x"}')['status']);
$t->check('...and a role write', 403 === $api('/fog/api/v1/role/1', $token, 'PUT', '{"name":"x"}')['status']);
$t->check('...and a user delete', 403 === $api('/fog/api/v1/user/22', $token, 'DELETE')['status']);
$t->check('...but still reads hosts: the flag is the credential routes only', 200 === $api('/fog/api/v1/host', $token)['status']);
$person = \FOG\Items\APIToken::PREFIX . 'person_minted_token_for_user_20';
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (20, ?, ?, 1, \'["*"]\')')->execute(['person', hash('sha256', $person)]);
$t->check('a token a person minted, with the same scope and owner, passes the permission gate', 403 !== $api('/fog/api/v1/user/22', $person, 'PUT', '{"description":"x"}')['status']);
// Agent enrollment needs an explicit agent.* scope on a scoped token
// (ADR 0052 D10, 2026-12-14). Both tokens hold '*', which does not name it,
// so both are refused. The routes live on the unversioned prefix only.
$t->check('a client token without an agent scope cannot mint an agent enrollment token', 403 === $api('/fog/agent/token', $token, 'POST', '{}')['status']);
$t->check('...nor decide an enrollment', 403 === $api('/fog/agent/enrollment/1/approve', $token, 'POST', '{}')['status']);
$t->check('...and the person token with scope *, same owner, is refused too', 403 === $api('/fog/agent/token', $person, 'POST', '{}')['status']);
$t->check('...on the approve gate as well', 403 === $api('/fog/agent/enrollment/1/approve', $person, 'POST', '{}')['status']);
// The boot PIN and webhook secret routes are open to a client token the
// same way: task.task and webhook.* are the control. The owner must hold
// them, or both tokens would get 403 from the scope check instead.
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (20, 'task.task'), (20, 'webhook.create'), (20, 'webhook.edit')");
foreach (
    [
        'a boot PIN for a multicast session' => ['/fog/api/v1/multicastsession/1/pin', 'POST', '{}'],
        'a boot PIN for an image' => ['/fog/api/v1/image/1/pin', 'POST', '{}'],
        'a webhook endpoint (its signing secret)' => ['/fog/api/v1/webhook', 'POST', '{}'],
        'a webhook secret rotation' => ['/fog/api/v1/webhook/1/rotate', 'POST', '{}']
    ] as $what => $route
) {
    $t->check("a client token passes the gate for {$what}", 403 !== $api($route[0], $token, $route[1], $route[2])['status']);
    $t->check("...and so does the person token, same owner and scope ({$what})", 403 !== $api($route[0], $person, $route[1], $route[2])['status']);
}
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 20 AND `rpName` IN ('task.task', 'webhook.create', 'webhook.edit')");

// ---------------------------------------------------------------------------
// D6 at request time, through the real router: each ends a token at once.
// ---------------------------------------------------------------------------
$reset();
$pdo->exec('DELETE FROM `apiTokens`');
$token = (string)$json($tok($grant, $basic(OC_ID_A, OC_SECRET_A)))['access_token'];
$t->check('a fresh client token works', 200 === $api('/fog/api/v1/host', $token)['status']);
$pdo->exec('UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocClientID` = \'' . OC_ID_A . "'");
$t->check('a disabled client ends its token', 401 === $api('/fog/api/v1/host', $token)['status']);
$pdo->exec('UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocClientID` = \'' . OC_ID_A . "'");
$t->check('...and it works again when the client is enabled', 200 === $api('/fog/api/v1/host', $token)['status']);
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 20');
$t->check('a user whose uAPIOnly is cleared ends the token', 401 === $api('/fog/api/v1/host', $token)['status']);
$t->check('...and ends the client\'s next token request', 401 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 20');
$pdo->exec('UPDATE `oauthClients` SET `ocSecretHash` = \'' . hash('sha256', 'rotated') . '\' WHERE `ocClientID` = \'' . OC_ID_A . "'");
$t->check('a rotated secret ends the next token request with the old one', 401 === $tok($grant, $basic(OC_ID_A, OC_SECRET_A))['status']);
$t->check('...and the new secret gets a token', 200 === $tok($grant, $basic(OC_ID_A, 'rotated'))['status']);

// ---------------------------------------------------------------------------
// An independent client: curl, and Python requests (authlib is not installed).
// ---------------------------------------------------------------------------
$reset();
$pdo->exec('DELETE FROM `apiTokens`');
$pdo->exec('UPDATE `oauthClients` SET `ocSecretHash` = \'' . hash('sha256', OC_SECRET_A) . '\' WHERE `ocClientID` = \'' . OC_ID_A . "'");
$bridge = null;
$python = trim((string)@shell_exec('command -v python3 2>/dev/null'));
$curl = trim((string)@shell_exec('command -v curl 2>/dev/null'));
$haveRequests = '' !== $python && 0 === (function ($p) { exec(escapeshellarg($p) . ' -c ' . escapeshellarg('import requests') . ' 2>/dev/null', $o, $rc); return $rc; })($python);
if ('' === $python || '' === $curl) {
    echo "SKIP independent clients: python3 or curl is missing\n";
} else {
    $pipes = [];
    $bridge = proc_open(
        array_merge([$python, __DIR__ . '/lib/oauth-cgi-bridge.py', __FILE__, $db], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
            'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
            'FOG_TEST_PASS' => false === getenv('FOG_TEST_PASS') ? '' : (string)getenv('FOG_TEST_PASS')]
    );
    $line = trim((string)fgets($pipes[1]));
    $port = 1 === preg_match('/^PORT (\d+)$/', $line, $m) ? (int)$m[1] : 0;
    $t->check('the HTTP bridge to the router started', $port > 0);
    if ($port > 0) {
        $base = 'http://127.0.0.1:' . $port;
        // curl, the way the RFC examples show it: --user does the Basic header.
        $out = shell_exec(
            escapeshellarg($curl) . ' -s -i --max-time 60 --user ' . escapeshellarg(OC_ID_A . ':' . OC_SECRET_A)
            . ' -d grant_type=client_credentials ' . escapeshellarg($base . OC_URI)
        );
        $parts = preg_split("/\r?\n\r?\n/", (string)$out, 2);
        $cb = (array)json_decode((string)($parts[1] ?? ''), true);
        $t->check('curl --user gets a token', 1 === preg_match('#^HTTP/1\.[01] 200#', (string)$parts[0]) && 'Bearer' === ($cb['token_type'] ?? ''));
        $t->check('...with Cache-Control: no-store on the wire', false !== stripos((string)$parts[0], 'cache-control: no-store'));
        $callOut = shell_exec(
            escapeshellarg($curl) . ' -s -o /dev/null -w %{http_code} --max-time 60 -H '
            . escapeshellarg('Authorization: Bearer ' . ($cb['access_token'] ?? 'none')) . ' ' . escapeshellarg($base . '/fog/api/v1/host')
        );
        $t->check('curl calls the API with that token', '200' === trim((string)$callOut));
        $out = shell_exec(
            escapeshellarg($curl) . ' -s -i --max-time 60 --user ' . escapeshellarg(OC_ID_A . ':wrong')
            . ' -d grant_type=client_credentials ' . escapeshellarg($base . OC_URI)
        );
        $parts = preg_split("/\r?\n\r?\n/", (string)$out, 2);
        $eb = (array)json_decode((string)($parts[1] ?? ''), true);
        $t->check('curl parses the RFC error: 401, invalid_client, WWW-Authenticate', 1 === preg_match('#^HTTP/1\.[01] 401#', (string)$parts[0]) && 'invalid_client' === ($eb['error'] ?? '') && false !== stripos((string)$parts[0], 'www-authenticate: Basic realm="fog"'));
        if ($haveRequests) {
            $py = shell_exec(
                escapeshellarg($python) . ' -I ' . escapeshellarg(__DIR__ . '/lib/oauth-requests-client.py') . ' '
                . escapeshellarg($base) . ' ' . escapeshellarg(OC_ID_A) . ' ' . escapeshellarg(OC_SECRET_A) . ' 2>&1'
            );
            $pj = (array)json_decode((string)$py, true);
            $t->check('Python requests (hand-built Basic header) gets a token', 200 === ($pj['token_status'] ?? 0) && 'Bearer' === ($pj['token_type'] ?? '') && true === ($pj['has_access_token'] ?? false));
            $t->check('...reads expires_in and scope as an OAuth library does', 3600 === ($pj['expires_in'] ?? 0) && 'host.edit host.view image.view' === ($pj['scope'] ?? ''));
            $t->check('...calls the API with it, and is refused out of scope', 200 === ($pj['api_status'] ?? 0) && 403 === ($pj['out_of_scope_status'] ?? 0));
            $t->check('...parses the RFC error body of a wrong secret', 401 === ($pj['bad_status'] ?? 0) && 'invalid_client' === ($pj['bad_error'] ?? '') && true === ($pj['bad_has_description'] ?? false) && 'Basic realm="fog"' === ($pj['bad_www_authenticate'] ?? ''));
        } else {
            echo "SKIP Python requests client: python3 has no requests module\n";
        }
    }
    proc_terminate($bridge);
    proc_close($bridge);
}

$t->finish();
