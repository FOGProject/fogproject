<?php
/**
 * The agent credential routes need an explicit agent.* scope on a scoped
 * token (ADR 0052 D10), the core: no database.
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. tokenScopeFor() maps exactly the four routes, and answers null for the
 *     routes that stay by design (boot PIN, webhook) and for the reads.
 *  2. The scope has to be NAMED. A scope list of '*', 'host.*' or
 *     'host.create' does not satisfy agent.enroll. 'agent.enroll' and
 *     'agent.*' do.
 *  3. The owner has to hold the scope too, so a token never exceeds its owner.
 *  4. A request with no scoped token bound passes the rule, so a session,
 *     basic auth, the fog-api-token headers and a NULL-scope Bearer token
 *     behave as before.
 *  5. The OpenAPI document names the scope in x-fog-token-scope on the four
 *     operations, and on no other.
 *
 * The requests through the real router, the allowed ones, the refusals and the
 * audit row are in tests/api-token-scopes-bearer.test.php, which needs a
 * database.
 *
 * Usage: php tests/agent-credential-token-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('agent-credential-token-scope');

$t = new FogChecks();

/** @var array<int, array<int, string>> $PERMS */
$PERMS = [];
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) use (&$PERMS) {
    if (false !== strpos($sql, 'FROM `roleUserAssoc`')
        && false !== strpos($sql, '`rpName`')
    ) {
        $rows = [];
        foreach ((array)($PERMS[(int)($params['userid'] ?? 0)] ?? []) as $p) {
            $rows[] = ['rpName' => $p];
        }
        return $rows;
    }
    return null;
};

$reset = function () {
    Authorization::resetCache();
    TokenScope::clear();
};

// ---------------------------------------------------------------------------
// 1. tokenScopeFor().
// ---------------------------------------------------------------------------
$t->check(
    'agenttokenmint needs agent.enroll',
    'agent.enroll' === Authorization::tokenScopeFor('agenttokenmint')
);
$t->check(
    'agentenrollmentdecide needs agent.approve',
    'agent.approve' === Authorization::tokenScopeFor('agentenrollmentdecide')
);
$t->check(
    'agenttokenrevoke needs agent.revoke',
    'agent.revoke' === Authorization::tokenScopeFor('agenttokenrevoke')
);
$t->check(
    'agentseatremove needs agent.revoke',
    'agent.revoke' === Authorization::tokenScopeFor('agentseatremove')
);
foreach (
    [
        'multicastsessionpin', 'imagepin', 'bootpinrevoke', 'webhookcreate',
        'webhookrotate', 'agenttokens', 'agentenrollments', 'agentenroll',
        'agentpoll', 'list', 'indiv', ''
    ] as $name
) {
    $t->check(
        "'$name' needs no token scope",
        null === Authorization::tokenScopeFor($name)
    );
}
// The exact map, so a fifth route cannot join without this test changing.
$t->check(
    'the map holds exactly the four routes',
    [
        'agenttokenmint' => 'agent.enroll',
        'agentenrollmentdecide' => 'agent.approve',
        'agenttokenrevoke' => 'agent.revoke',
        'agentseatremove' => 'agent.revoke',
    ] == (new \ReflectionClass(Authorization::class))->getConstant('API_ROUTE_TOKEN_SCOPES')
);

// ---------------------------------------------------------------------------
// 2 and 3. The explicit rule, and the owner cap.
// ---------------------------------------------------------------------------
$holds = new \ReflectionMethod(Authorization::class, '_boundTokenHoldsScope');
$holds->setAccessible(true);
$passes = function ($scopes, $need = 'agent.enroll') use ($holds, $reset) {
    $reset();
    TokenScope::bind(1, $scopes);
    return $holds->invoke(null, $need);
};

$PERMS = [1 => ['*']];
foreach (
    [
        '["host.*"]' => ['host.*'],
        '["host.create"]' => ['host.create'],
        '["*"]' => ['*'],
        '["host.*","agent.approve"]' => ['host.*', 'agent.approve'],
        '[]' => []
    ] as $label => $scopes
) {
    $t->check(
        "scopes $label do not satisfy agent.enroll",
        false === $passes($scopes)
    );
}
$t->check(
    'scopes ["agent.enroll"] satisfy agent.enroll',
    true === $passes(['agent.enroll'])
);
$t->check(
    'scopes ["agent.*"] satisfy agent.enroll',
    true === $passes(['agent.*'])
);
$t->check(
    'scopes ["host.create","agent.enroll"] satisfy agent.enroll',
    true === $passes(['host.create', 'agent.enroll'])
);
$t->check(
    'scopes ["agent.enroll"] do not satisfy agent.approve',
    false === $passes(['agent.enroll'], 'agent.approve')
);
$t->check(
    'scopes ["agent.*"] satisfy agent.revoke',
    true === $passes(['agent.*'], 'agent.revoke')
);

// The owner has to hold it.
$PERMS = [1 => ['host.create']];
$t->check(
    'an owner without agent.enroll fails even with the scope',
    false === $passes(['agent.enroll'])
);
$t->check(
    'an owner without agent.enroll fails even with agent.*',
    false === $passes(['agent.*'])
);
$PERMS = [1 => ['host.create', 'agent.enroll']];
$t->check(
    'an owner that holds agent.enroll passes with the scope',
    true === $passes(['agent.enroll'])
);
$PERMS = [1 => ['host.create', 'agent.*']];
$t->check(
    'an owner that holds agent.* passes with the scope',
    true === $passes(['agent.enroll'])
);
$PERMS = [1 => ['host.create', 'agent.approve']];
$t->check(
    'an owner that holds only agent.approve fails agent.enroll',
    false === $passes(['agent.*'])
);

// ---------------------------------------------------------------------------
// 4. No scoped token bound: the rule does not apply.
// ---------------------------------------------------------------------------
$PERMS = [1 => ['host.create']];
$reset();
$t->check(
    'no token bound: the rule passes',
    true === $holds->invoke(null, 'agent.enroll')
);
$reset();
TokenScope::bind(1, null);
$t->check(
    'a NULL-scope token: the rule passes',
    true === $holds->invoke(null, 'agent.enroll')
);
$reset();
TokenScope::bind(1, null, true);
$t->check(
    'a NULL-scope client token: the rule passes',
    true === $holds->invoke(null, 'agent.enroll')
);

// ---------------------------------------------------------------------------
// 5. The OpenAPI document names the scope next to x-fog-permission.
// ---------------------------------------------------------------------------
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-agent-credential-token-scope-test');
}
$doc = json_decode((string)json_encode(\FOG\Router\OpenAPI::document(false)), true);
$paths = (array)($doc['paths'] ?? []);
$t->check(
    'unversioned POST /agent/token carries x-fog-token-scope agent.enroll',
    'agent.enroll' === ($paths['/agent/token']['post']['x-fog-token-scope'] ?? null)
    && 'host.create' === ($paths['/agent/token']['post']['x-fog-permission'] ?? null)
);
$t->check(
    'unversioned DELETE /agent/token/{id} carries agent.revoke',
    'agent.revoke' === ($paths['/agent/token/{id}']['delete']['x-fog-token-scope'] ?? null)
);
$t->check(
    'unversioned POST /host/{id}/seat/remove carries agent.revoke',
    'agent.revoke' === ($paths['/host/{id}/seat/remove']['post']['x-fog-token-scope'] ?? null)
);
$decide = null;
foreach ($paths as $path => $ops) {
    if (0 === strpos((string)$path, '/agent/enrollment/')) {
        $decide = $ops['post']['x-fog-token-scope'] ?? null;
    }
}
$t->check('the enrollment decision carries agent.approve', 'agent.approve' === $decide);
$t->check(
    'a boot PIN operation carries no token scope',
    !isset($paths['/multicastsession/{id}/pin']['post']['x-fog-token-scope'])
);
$t->check(
    'the enrollment list carries no token scope',
    !isset($paths['/agent/tokens']['get']['x-fog-token-scope'])
);

// The v1 oauth2 scheme lists the scopes an OAuth client may hold.
$v1 = json_decode((string)json_encode(\FOG\Router\OpenAPI::document(true)), true);
$oauthScopes = (array)($v1['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['scopes'] ?? []);
foreach (['agent.enroll', 'agent.approve', 'agent.revoke'] as $scope) {
    $t->check("the v1 oauth2 scopes list $scope", array_key_exists($scope, $oauthScopes));
}

$t->finish();
