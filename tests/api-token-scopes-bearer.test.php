<?php
/**
 * API token scopes and expiry through the real router (ADR 0052).
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), with a real Bearer token.
 * tests/api-token-scopes.test.php pins the logic with no database; this pins
 * that RouteAuth::_testBearer() binds the token's scope list so a request is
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
    'fog_scope_hwm' => ['hwm', '["hardwaremodel.*","savedfilter.*"]', null],
    'fog_scope_hwm_only' => ['hwmonly', '["hardwaremodel.*"]', null],
    'fog_scope_hosts' => ['hosts', '["host.*"]', null],
    'fog_scope_future' => ['future', '["host.view"]', $future],
    'fog_scope_onetype' => ['onetype', '["task.*","tasktype.1"]', null],
    'fog_scope_alltypes' => ['alltypes', '["task.*","tasktype.*"]', null],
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

// #4216: a write of a task type needs tasktype.* too, through the real router.
$typeArgs = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `ttKernelArgs` FROM `taskTypes` WHERE `ttID` = 1')->fetchColumn();
};
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`, `ttKernelArgs`, `ttInitrd`)"
    . " VALUES (1, 'Deploy', '', 'bug', 'type=down', '')"
    . " ON DUPLICATE KEY UPDATE `ttKernelArgs` = 'type=down'");
foreach (['/fog/tasktype/1', '/fog/api/v1/tasktype/1'] as $uri) {
    $r = $as('fog_scope_onetype', 'PUT', $uri, '{"kernelArgs":"mode=wipe"}');
    $t->check("one task type: PUT $uri is 403, got " . $r['status'], 403 === $r['status']);
    $t->check(
        "one task type: PUT $uri names the scope it needs",
        false !== strpos((string)($r['headers']['www-authenticate'] ?? ''), 'tasktype.*')
    );
    $t->check("one task type: PUT $uri changed nothing", 'type=down' === $typeArgs());
    $r = $as('fog_scope_onetype', 'GET', $uri);
    $t->check("one task type: GET $uri is 200, got " . $r['status'], 200 === $r['status']);
}
$t->check(
    'one task type: each refusal has a denied audit row',
    2 === (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied' AND `alPermission` = 'tasktype.*'"
    )->fetchColumn()
);
$r = $as('fog_scope_alltypes', 'PUT', '/fog/tasktype/1', '{"kernelArgs":"type=down changed"}');
$t->check('all task types: PUT is 200, got ' . $r['status'], 200 === $r['status']);
$t->check('all task types: PUT is stored', 'type=down changed' === $typeArgs());

// An empty list denies everything.
$r = $as('fog_scope_none', 'GET', '/fog/host/1');
$t->check('scope []: GET host is 403, got ' . $r['status'], 403 === $r['status']);

// Scorecard row 75: a scope miss names the scope it needed (RFC 6750
// section 3.1). Status and body unchanged.
$wwwAuth = static function ($r) {
    return (string)($r['headers']['www-authenticate'] ?? '');
};
foreach (
    [
        ['fog_scope_view', 'DELETE', '/fog/host/2', 'host.delete'],
        ['fog_scope_view', 'GET', '/fog/image/1', 'image.view'],
        ['fog_scope_none', 'GET', '/fog/host/1', 'host.view'],
        ['fog_scope_view', 'PUT', '/fog/api/v1/host/1', 'host.edit'],
    ] as $case
) {
    list($tok, $verb, $uri, $scope) = $case;
    $r = $as($tok, $verb, $uri, 'PUT' === $verb ? '{"description":"scoped"}' : '');
    $t->check(
        "row 75: $tok $verb $uri sends insufficient_scope for $scope (got " . $wwwAuth($r) . ')',
        403 === $r['status']
        && 'Bearer error="insufficient_scope", scope="' . $scope . '"' === $wwwAuth($r)
    );
    $t->check("row 75: $tok $verb $uri keeps code auth.forbidden", 'auth.forbidden' === $code($r));
}
// Row 75: a handler's own 403 (Authorization::assertPermission()) names the
// scope too. A hardware model's firmware policy also needs firmware.approve
// (#2651), which this token's list does not name.
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'scope-model')");
$r = $as('fog_scope_hwm', 'PUT', '/fog/hardwaremodel/1', '{"firmwarePolicy":"none"}');
$t->check(
    'row 75: a handler refusal names firmware.approve (got ' . $r['status'] . ' ' . $wwwAuth($r) . ')',
    403 === $r['status'] && 'Bearer error="insufficient_scope", scope="firmware.approve"' === $wwwAuth($r)
);
$r = $as('fog_scope_hwm', 'PUT', '/fog/hardwaremodel/1', '{"description":"scoped"}');
$t->check('row 75: the same token without the policy change is 200 (got ' . $r['status'] . ')', 200 === $r['status']);
// A global saved filter needs savedfilter.create.
$filter = '{"table":"host","name":"scoped-global","value":"x","global":true}';
$r = $as('fog_scope_hwm_only', 'POST', '/fog/system/savedfilters', $filter);
$t->check(
    'row 75: a global saved filter refusal names savedfilter.create (got ' . $r['status'] . ' ' . $wwwAuth($r) . ')',
    403 === $r['status'] && 'Bearer error="insufficient_scope", scope="savedfilter.create"' === $wwwAuth($r)
);
$r = $as('fog_scope_hwm', 'POST', '/fog/system/savedfilters', $filter);
$t->check('row 75: with savedfilter.* in the list it saves (got ' . $r['status'] . ')', 200 === $r['status'] || 201 === $r['status']);
// A handler's own task type check (Authorization::assertTaskType()): host.*
// covers host.task, but the list does not name tasktype.4. The task type
// must exist: tasktype.N is in the scope registry only for a known type.
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`, `ttKernel`, `ttKernelArgs`, `ttType`, `ttIsAdvanced`, `ttIsAccess`) '
    . "VALUES (4, 'Memory Test', 'd', 'icon', 'k', 'a', 'fog', 0, 'both')"
);
$r = $as('fog_scope_hosts', 'POST', '/fog/host/1/task', '{"taskTypeID":4}');
$t->check(
    'row 75: a task start without tasktype.4 names it (got ' . $r['status'] . ' ' . $wwwAuth($r) . ')',
    403 === $r['status'] && 'Bearer error="insufficient_scope", scope="tasktype.4"' === $wwwAuth($r)
);
// A global saved filter's edit and delete name savedfilter.edit and .delete.
$pdo->exec(
    "INSERT INTO `savedFilters` (`sfID`, `sfUserID`, `sfCreatorID`, `sfTable`, `sfName`, `sfValue`, `sfModifiedTime`) "
    . "VALUES (91, NULL, 1, 'host', 'scoped-everyone', 'x', NOW())"
);
$r = $as('fog_scope_hwm_only', 'PUT', '/fog/system/savedfilter/91', '{"name":"renamed"}');
$t->check(
    'row 75: a global saved filter edit names savedfilter.edit (got ' . $r['status'] . ' ' . $wwwAuth($r) . ')',
    403 === $r['status'] && 'Bearer error="insufficient_scope", scope="savedfilter.edit"' === $wwwAuth($r)
);
$r = $as('fog_scope_hwm_only', 'DELETE', '/fog/system/savedfilter/91');
$t->check(
    'row 75: a global saved filter delete names savedfilter.delete (got ' . $r['status'] . ' ' . $wwwAuth($r) . ')',
    403 === $r['status'] && 'Bearer error="insufficient_scope", scope="savedfilter.delete"' === $wwwAuth($r)
);
// The token HOLDS savedfilter.* but its owner does not: the same 403, and a
// wider token would not help, so no header.
foreach (['PUT' => '{"name":"renamed"}', 'DELETE' => ''] as $verb => $body) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $verb,
        '/fog/system/savedfilter/91',
        $body,
        ['HTTP_AUTHORIZATION' => 'Bearer fog_scope_hwm', 'SNAP_PERMS' => 'host.view'],
        false
    );
    $t->check(
        "row 75: $verb a global filter, token holds savedfilter.* but the owner does not: 403, no header (got "
        . $r['status'] . ' ' . $wwwAuth($r) . ')',
        403 === $r['status'] && '' === $wwwAuth($r)
    );
}
$t->check(
    'row 75: the global filter was left alone',
    'scoped-everyone' === $pdo->query('SELECT `sfName` FROM `savedFilters` WHERE `sfID` = 91')->fetchColumn()
);
// The owner does not hold the permission: a wider token would not help, so
// it is not a scope miss.
$r = wsafeRequest(
    __FILE__,
    $db,
    'GET',
    '/fog/image/1',
    '',
    ['HTTP_AUTHORIZATION' => 'Bearer fog_scope_view', 'SNAP_PERMS' => 'host.view'],
    false
);
$t->check('row 75: an owner without image.view is 403 (got ' . $r['status'] . ')', 403 === $r['status']);
$t->check('row 75: and sends no WWW-Authenticate', '' === $wwwAuth($r));
$r = wsafeRequest(
    __FILE__,
    $db,
    'GET',
    '/fog/image/1',
    '',
    ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'SNAP_PERMS' => 'host.view'],
    false
);
$t->check('row 75: a full-access token whose owner lacks it: 403, no WWW-Authenticate', 403 === $r['status'] && '' === $wwwAuth($r));
// Not a token: the legacy headers and a session send no such header.
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/image/1', '', ['SNAP_PERMS' => 'host.view'], true);
$t->check('row 75: the legacy headers refused: 403, no WWW-Authenticate (got ' . $r['status'] . ')', 403 === $r['status'] && '' === $wwwAuth($r));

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
    $t->check(
        "row 75: mint with $tok names the scope it missed first (fog_ag_approve: the route's host.create)",
        'Bearer error="insufficient_scope", scope="'
            . ('fog_ag_approve' === $tok ? 'host.create' : 'agent.enroll') . '"'
        === (string)($r['headers']['www-authenticate'] ?? '')
    );
    $t->check("mint with $tok minted nothing", $before === $tokenCount());
}
$t->check(
    'the audit log records the denied agent.enroll scope for each refusal',
    // fog_ag_approve fails the route permission (host.create) first, so its
    // denial names host.create. The other four reach the scope test.
    4 === $deniedFor('agent.enroll') - $deniedBefore
);
// Row 75: an OAuth client token is never given a credential node, reads
// included (ADR 0054 D3), so naming that scope would send the client after
// one it cannot get. Same 403, no header. A user token with the same scope
// list does get the header: the scope is one it could be issued.
foreach (['/fog/user/2' => 'user.view', '/fog/role' => 'role.view'] as $uri => $scope) {
    $r = $as('fog_ag_client_wild', 'GET', $uri);
    $t->check("row 75: client token GET $uri is 403 (got {$r['status']})", 403 === $r['status']);
    $t->check(
        "row 75: client token GET $uri names no scope a client cannot hold (got " . $wwwAuth($r) . ')',
        '' === $wwwAuth($r)
    );
    $r = $as('fog_ag_hostwild', 'GET', $uri);
    $t->check(
        "row 75: user token GET $uri names $scope (got " . $wwwAuth($r) . ')',
        403 === $r['status'] && 'Bearer error="insufficient_scope", scope="' . $scope . '"' === $wwwAuth($r)
    );
}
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
// Row 75: a session refusal sends no WWW-Authenticate.
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/image/1', '', $sessionEnv + ['SNAP_PERMS' => 'host.view'], false);
$t->check('row 75: a session refused is 403 with no WWW-Authenticate (got ' . $r['status'] . ')', 403 === $r['status'] && !isset($r['headers']['www-authenticate']));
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
$t->check('row 75: that refusal is not a scope miss: no WWW-Authenticate', !isset($r['headers']['www-authenticate']));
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
