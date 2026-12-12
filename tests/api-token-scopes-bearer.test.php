<?php
/**
 * API token scopes and expiry through the real router (ADR 0052).
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), with a real Bearer token.
 * tests/api-token-scopes.test.php pins the logic with no database; this pins
 * that Route::_testBearer() binds the token's scope list so a request is
 * actually refused, and that an expired token answers the expiry code.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-token-scopes-bearer.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api token scopes bearer: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// User 1 is an administrator by role; the tokens narrow that.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'scope-test-admin')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'scopehost1'), (2, 'scopehost2')");

$past = date('Y-m-d H:i:s', time() - 86400);
$future = date('Y-m-d H:i:s', time() + 86400);
$issue = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atExpires`) '
    . 'VALUES (1, ?, ?, 1, ?, ?)'
);
$tokens = [
    'fog_scope_view' => ['view', '["host.view"]', null],
    'fog_scope_edit' => ['edit', '["host.view","host.edit"]', null],
    'fog_scope_none' => ['none', '[]', null],
    'fog_scope_future' => ['future', '["host.view"]', $future],
    'fog_scope_expired' => ['expired', null, $past],
];
foreach ($tokens as $plain => $cols) {
    $issue->execute([$cols[0], hash('sha256', $plain), $cols[1], $cols[2]]);
}

$as = static function ($token, $method, $uri, $body = '') use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        $body,
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        false
    );
};
$code = static function ($r) {
    $b = json_decode($r['body'], true);
    return is_array($b) ? (string)($b['code'] ?? '') : '';
};

// The grandfathered token (no list) keeps what the owner holds.
$r = $as(WSAFE_BEARER, 'GET', '/fog/host/1');
$t->check('a token with no scope list reads a host: ' . $r['status'], 200 === $r['status']);

// A token scoped to host.view.
$r = $as('fog_scope_view', 'GET', '/fog/host/1');
$t->check('scoped host.view: GET host is 200, got ' . $r['status'], 200 === $r['status']);
$r = $as('fog_scope_view', 'DELETE', '/fog/host/2');
$t->check('scoped host.view: DELETE host is 403, got ' . $r['status'], 403 === $r['status']);
$t->check(
    'scoped host.view: the host was not deleted',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 2')->fetchColumn()
);
$r = $as('fog_scope_view', 'GET', '/fog/image/1');
$t->check('scoped host.view: GET image is 403, got ' . $r['status'], 403 === $r['status']);

// PATCH is the same route as PUT, so a scope narrows it the same way (ADR 0050
// section 9): host.view cannot write by either verb; host.edit can by both.
foreach (['PUT', 'PATCH'] as $verb) {
    foreach (['/fog/host/1', '/fog/api/v1/host/1'] as $uri) {
        $r = $as('fog_scope_view', $verb, $uri, '{"description":"scoped"}');
        $t->check("scoped host.view: $verb $uri is 403, got " . $r['status'], 403 === $r['status']);
        $r = $as('fog_scope_edit', $verb, $uri, '{"description":"scoped"}');
        $t->check("scoped host.edit: $verb $uri is 200, got " . $r['status'], 200 === $r['status']);
        $r = $as('fog_scope_none', $verb, $uri, '{"description":"scoped"}');
        $t->check("scope []: $verb $uri is 403, got " . $r['status'], 403 === $r['status']);
    }
}

// An empty list denies everything.
$r = $as('fog_scope_none', 'GET', '/fog/host/1');
$t->check('scope []: GET host is 403, got ' . $r['status'], 403 === $r['status']);

// A future expiry works; a past one answers the expiry code.
$r = $as('fog_scope_future', 'GET', '/fog/host/1');
$t->check('a future expiry still authenticates, got ' . $r['status'], 200 === $r['status']);
$r = $as('fog_scope_expired', 'GET', '/fog/host/1');
$t->check('an expired token answers 401, got ' . $r['status'], 401 === $r['status']);
$t->check('the expired code is auth.token_expired, got ' . $code($r), 'auth.token_expired' === $code($r));
$t->check(
    'the expired answer carries WWW-Authenticate: Bearer error="invalid_token"',
    false !== strpos((string)($r['headers']['www-authenticate'] ?? ''), 'error="invalid_token"')
);
// The same under /api/v1/, where the refusal is the versioned envelope.
$r = $as('fog_scope_expired', 'GET', '/fog/api/v1/host/1');
$t->check('v1: an expired token answers 401, got ' . $r['status'], 401 === $r['status']);
$t->check('v1: the expired code is auth.token_expired, got ' . $code($r), 'auth.token_expired' === $code($r));
$t->check(
    'v1: the expired answer carries WWW-Authenticate: Bearer error="invalid_token"',
    false !== strpos((string)($r['headers']['www-authenticate'] ?? ''), 'error="invalid_token"')
);
$r = $as('fog_scope_unknown', 'GET', '/fog/host/1');
$t->check('an unknown token is still auth.token_invalid, got ' . $code($r), 401 === $r['status'] && 'auth.token_invalid' === $code($r));
$t->check('the invalid answer has no WWW-Authenticate header', !isset($r['headers']['www-authenticate']));

$t->finish();
