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

/**
 * The child runs this before the request. A session request that changes
 * data needs the session's CSRF token, so SNAP_CSRF seeds one.
 *
 * @param object $db the fake database handle, unused on a real database
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    if ('1' === (string)getenv('SNAP_CSRF')) {
        $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'agent-scope-csrf';
    }
}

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

// ---------------------------------------------------------------------------
// The agent credential routes need an explicit agent.* scope on a scoped or
// client token (ADR 0052 D10). The route permission is host.create, host.edit
// or host.delete, and host.*, '*' and the host action alone do not satisfy
// the second test. A session, basic auth and a NULL-scope token keep today's
// checks.
// ---------------------------------------------------------------------------
// A client is bound to an API-only user, so it gets user 2.
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 2');
$pdo->exec("INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`) VALUES (1, 'agentclient', '" . hash('sha256', 'agentclient-secret') . "', 2, 'agentclient', '[\"host.*\"]')");
// A session request that changes data carries the session's CSRF token.
$sessionEnv = ['SNAP_SESSION' => '1', 'SNAP_CSRF' => '1', 'HTTP_X_CSRF_TOKEN' => 'agent-scope-csrf'];
$agentTokens = [
    'fog_ag_hostwild' => ['["host.*"]', null],
    'fog_ag_create' => ['["host.create"]', null],
    'fog_ag_edit' => ['["host.edit"]', null],
    'fog_ag_delete' => ['["host.delete"]', null],
    'fog_ag_star' => ['["*"]', null],
    'fog_ag_client_wild' => ['["host.*"]', 1],
    'fog_ag_client_enroll' => ['["host.create","agent.enroll"]', 1],
    'fog_ag_enroll' => ['["host.create","agent.enroll"]', null],
    'fog_ag_approve' => ['["host.edit","agent.approve"]', null],
    'fog_ag_revoke_del' => ['["host.delete","agent.revoke"]', null],
    'fog_ag_revoke_edit' => ['["host.edit","agent.revoke"]', null],
    'fog_ag_wildcard' => ['["host.*","agent.*"]', null],
    'fog_ag_wrongscope' => ['["host.create","agent.approve"]', null],
];
$issueAgent = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atClientID`) '
    . 'VALUES (?, ?, ?, 1, ?, ?)'
);
foreach ($agentTokens as $plain => $cols) {
    $issueAgent->execute([null === $cols[1] ? 1 : 2, $plain, hash('sha256', $plain), $cols[0], $cols[1]]);
}
// A basic-auth password for user 1, for the case that skips the token check.
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')
    ->execute([password_hash('agentbasicpw', PASSWORD_DEFAULT)]);

$expires = date('Y-m-d H:i:s', time() + 86400);
$mint = json_encode(['name' => 'rollout', 'uses' => 1, 'expires' => $expires]);
$newToken = static function () use ($pdo) {
    $pdo->exec(
        "INSERT INTO `agentEnrollToken` (`atName`, `atHash`, `atUses`, `atExpires`, `atCreatedBy`, `atCreated`) "
        . "VALUES ('seed', 'h', 1, NOW() + INTERVAL 1 DAY, 'test', NOW())"
    );
    return (int)$pdo->lastInsertId();
};
$newEnrollment = static function () use ($pdo) {
    $pdo->exec(
        "INSERT INTO `agentEnrollment` (`aeFingerprint`, `aeCSR`, `aeState`, `aeCreated`, `aeUpdated`) "
        . "VALUES ('" . bin2hex(random_bytes(8)) . "', 'csr', 'pending', NOW(), NOW())"
    );
    return (int)$pdo->lastInsertId();
};
$newSeat = static function () use ($pdo) {
    $pdo->exec("DELETE FROM `hostAgents` WHERE `haHostID` = 1");
    $pdo->exec(
        "INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`, `haVersion`, `haCheckin`) "
        . "VALUES (1, 'windows', '" . bin2hex(random_bytes(8)) . "', '1', NOW())"
    );
};
$tokenCount = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `agentEnrollToken`')->fetchColumn();
};
$deniedFor = static function ($scope) use ($pdo) {
    $q = $pdo->prepare(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied' AND `alType` = 'access.api' AND `alPermission` = ?"
    );
    $q->execute([$scope]);
    return (int)$q->fetchColumn();
};

// -- Mint: POST /agent/token, agent.enroll --
$deniedBefore = $deniedFor('agent.enroll');
foreach (['fog_ag_hostwild', 'fog_ag_create', 'fog_ag_star', 'fog_ag_client_wild', 'fog_ag_approve'] as $tok) {
    $before = $tokenCount();
    $r = $as($tok, 'POST', '/fog/agent/token', $mint);
    $t->check("mint with $tok is 403, got " . $r['status'], 403 === $r['status']);
    $t->check("mint with $tok: code is auth.forbidden, got " . $code($r), 'auth.forbidden' === $code($r));
    $t->check("mint with $tok minted nothing", $before === $tokenCount());
}
$t->check(
    'the audit log records the denied agent.enroll scope for each refusal',
    // fog_ag_approve fails the route permission (host.create) first, so its
    // denial names host.create. The other four reach the scope test.
    4 === $deniedFor('agent.enroll') - $deniedBefore
);
foreach (['fog_ag_enroll', 'fog_ag_client_enroll', 'fog_ag_wildcard'] as $tok) {
    $before = $tokenCount();
    $r = $as($tok, 'POST', '/fog/agent/token', $mint);
    $t->check("mint with $tok is 200, got " . $r['status'], 200 === $r['status']);
    $t->check("mint with $tok stored a token", $before + 1 === $tokenCount());
}
// agent.enroll alone is not enough: the route permission host.create is still
// checked first and is unchanged.
$pdo->exec("INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, 'agonly', '" . hash('sha256', 'fog_ag_only') . "', 1, '[\"agent.enroll\"]')");
$r = $as('fog_ag_only', 'POST', '/fog/agent/token', $mint);
$t->check('mint with agent.enroll and no host.create is 403, got ' . $r['status'], 403 === $r['status']);
// A NULL-scope token, the legacy headers, basic auth and a session keep today's checks.
$r = $as(WSAFE_BEARER, 'POST', '/fog/agent/token', $mint);
$t->check('mint with a NULL-scope token is 200, got ' . $r['status'], 200 === $r['status']);
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/agent/token', $mint, [], true);
$t->check('mint with the fog-api-token headers is 200, got ' . $r['status'], 200 === $r['status']);
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/agent/token',
    $mint,
    [
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:agentbasicpw')
    ],
    false
);
$t->check('mint with basic auth is 200, got ' . $r['status'], 200 === $r['status']);
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/agent/token', $mint, $sessionEnv, false);
$t->check('mint with a session is 200, got ' . $r['status'], 200 === $r['status']);
// A role without host.create is still refused for a token that names the scope.
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/agent/token',
    $mint,
    ['HTTP_AUTHORIZATION' => 'Bearer fog_ag_enroll', 'SNAP_PERMS' => 'host.create'],
    false
);
$t->check('mint: an owner without agent.enroll is 403 even with the scope, got ' . $r['status'], 403 === $r['status']);
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/agent/token',
    $mint,
    ['HTTP_AUTHORIZATION' => 'Bearer fog_ag_enroll', 'SNAP_PERMS' => 'host.create,agent.enroll'],
    false
);
$t->check('mint: an owner that holds agent.enroll is 200 with the scope, got ' . $r['status'], 200 === $r['status']);

// -- Revoke a token: DELETE /agent/token/{id}, agent.revoke --
$id = $newToken();
$deniedBefore = $deniedFor('agent.revoke');
foreach (['fog_ag_delete', 'fog_ag_hostwild', 'fog_ag_star', 'fog_ag_wrongscope'] as $tok) {
    $r = $as($tok, 'DELETE', '/fog/agent/token/' . $id);
    $t->check("revoke with $tok is 403, got " . $r['status'], 403 === $r['status']);
}
$t->check(
    'revoke refusals left the token in place',
    1 === (int)$pdo->query("SELECT COUNT(*) FROM `agentEnrollToken` WHERE `atID` = $id")->fetchColumn()
);
$t->check(
    'the audit log records the denied agent.revoke scope',
    $deniedFor('agent.revoke') - $deniedBefore >= 1
);
$r = $as('fog_ag_revoke_del', 'DELETE', '/fog/agent/token/' . $id);
$t->check('revoke with host.delete and agent.revoke is 200, got ' . $r['status'], 200 === $r['status']);
$t->check(
    'revoke deleted the token',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `agentEnrollToken` WHERE `atID` = $id")->fetchColumn()
);
$id = $newToken();
$r = $as(WSAFE_BEARER, 'DELETE', '/fog/agent/token/' . $id);
$t->check('revoke with a NULL-scope token is 200, got ' . $r['status'], 200 === $r['status']);
$id = $newToken();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/agent/token/' . $id, '', $sessionEnv, false);
$t->check('revoke with a session is 200, got ' . $r['status'], 200 === $r['status']);

// -- Decide an enrollment: POST /agent/enrollment/{id}/deny, agent.approve --
$id = $newEnrollment();
$deniedBefore = $deniedFor('agent.approve');
foreach (['fog_ag_edit', 'fog_ag_hostwild', 'fog_ag_star', 'fog_ag_enroll'] as $tok) {
    foreach (['approve', 'deny'] as $verb) {
        $r = $as($tok, 'POST', "/fog/agent/enrollment/$id/$verb");
        $t->check("$verb with $tok is 403, got " . $r['status'], 403 === $r['status']);
    }
}
$t->check(
    'the audit log records the denied agent.approve scope',
    // fog_ag_enroll fails the route permission (host.edit) first, so only
    // the other three tokens reach the scope test, once per verb.
    6 === $deniedFor('agent.approve') - $deniedBefore
);
$t->check(
    'the refusals left the enrollment pending',
    'pending' === (string)$pdo->query("SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = $id")->fetchColumn()
);
$r = $as('fog_ag_approve', 'POST', "/fog/agent/enrollment/$id/deny");
$t->check('deny with host.edit and agent.approve is 200, got ' . $r['status'], 200 === $r['status']);
$t->check(
    'deny stored the denied state',
    'denied' === (string)$pdo->query("SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = $id")->fetchColumn()
);
$id = $newEnrollment();
$r = $as(WSAFE_BEARER, 'POST', "/fog/agent/enrollment/$id/deny");
$t->check('deny with a NULL-scope token is 200, got ' . $r['status'], 200 === $r['status']);
// approve reaches the handler for a token that names the scope: a pending row
// with no host answers 409, which is the handler and not the gate.
$id = $newEnrollment();
$r = $as('fog_ag_approve', 'POST', "/fog/agent/enrollment/$id/approve");
$t->check('approve with agent.approve passes the gate (409 from the handler), got ' . $r['status'], 409 === $r['status']);

// -- Remove a seat: POST /host/{id}/seat/remove, agent.revoke, both prefixes --
$body = '{"os":"windows"}';
foreach (['/fog/host/1/seat/remove', '/fog/api/v1/host/1/seat/remove'] as $uri) {
    $newSeat();
    foreach (['fog_ag_edit', 'fog_ag_hostwild', 'fog_ag_star', 'fog_ag_approve'] as $tok) {
        $r = $as($tok, 'POST', $uri, $body);
        $t->check("seat remove $uri with $tok is 403, got " . $r['status'], 403 === $r['status']);
    }
    $t->check(
        "seat remove $uri: the refusals left the seat",
        1 === (int)$pdo->query('SELECT COUNT(*) FROM `hostAgents` WHERE `haHostID` = 1')->fetchColumn()
    );
    $r = $as('fog_ag_revoke_edit', 'POST', $uri, $body);
    $t->check("seat remove $uri with host.edit and agent.revoke is 200, got " . $r['status'], 200 === $r['status']);
    $t->check(
        "seat remove $uri removed the seat",
        0 === (int)$pdo->query('SELECT COUNT(*) FROM `hostAgents` WHERE `haHostID` = 1')->fetchColumn()
    );
}
$newSeat();
$r = $as(WSAFE_BEARER, 'POST', '/fog/host/1/seat/remove', $body);
$t->check('seat remove with a NULL-scope token is 200, got ' . $r['status'], 200 === $r['status']);
$newSeat();
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/host/1/seat/remove', $body, $sessionEnv, false);
$t->check('seat remove with a session is 200, got ' . $r['status'], 200 === $r['status']);

// The reads and the routes that stay by design need no agent scope.
$r = $as('fog_ag_hostwild', 'GET', '/fog/agent/tokens');
$t->check('GET /agent/tokens with host.* is 200 (host.view), got ' . $r['status'], 200 === $r['status']);

$t->finish();
