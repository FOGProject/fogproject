<?php
/**
 * API token scopes and expiry (ADR 0052), the core: no database.
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. narrow() is the whole of the scope grammar. A scope never grants what
 *     the owner does not hold, so a role change narrows a token and never
 *     widens it.
 *  2. The narrowing sits in Authorization::getPermissions(), AFTER the cache.
 *     Narrowing before the cache write would poison it: a later question
 *     about the same user in the same request, with the token cleared, would
 *     answer the narrowed list.
 *  3. The scope list applies to the token's OWNER only. A question about any
 *     other user -- an impersonation target above all -- is not narrowed.
 *  4. isUnrestricted() answers false for a token scoped below '*'.
 *  5. generate() refuses a scope the owner, the bound token or the issuer
 *     does not hold, and refuses a scope that does not parse.
 *  6. lookup() answers 'expired' only for a token that would otherwise
 *     work; a disabled token that is also expired answers 'invalid'.
 *
 * The Bearer request itself is driven through the real router in
 * tests/api-token-scopes-bearer.test.php, which needs a database.
 *
 * Usage: php tests/api-token-scopes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Auth\SiteScope;
use FOG\Auth\TokenScope;
use FOG\Items\APIToken;
use FOG\Util\TokenIssueForm;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-token-scopes');

$t = new FogChecks();

// Role permissions by user id, and the apiTokens rows by hash.
/** @var array<int, array<int, string>> $PERMS */
$PERMS = [];
/** @var array<string, array<string, mixed>> $TOKENS */
$TOKENS = [];
/** @var array<int, bool> $USERS */
$USERS = [1 => true, 2 => true];
$MAXDAYS = '0';

// A model's `table`.* row: every column the manifest lists, so the model
// reads no missing key.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$rowOf = function ($table, array $over) use ($manifest) {
    $cols = array_keys($manifest['tables'][$table]['columns']);
    return $over + array_fill_keys($cols, '');
};

$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) use (&$PERMS, &$TOKENS, &$USERS, &$MAXDAYS, $rowOf) {
    if (false !== strpos($sql, 'FROM `roleUserAssoc`')
        && false !== strpos($sql, '`rpName`')
    ) {
        $rows = [];
        foreach ((array)($PERMS[(int)($params['userid'] ?? 0)] ?? []) as $p) {
            $rows[] = ['rpName' => $p];
        }
        return $rows;
    }
    if (false !== strpos($sql, 'FROM `apiTokens`')
        && false !== strpos($sql, 'COUNT(*)')
    ) {
        return ['cnt' => 0];
    }
    if (false !== strpos($sql, 'FROM `apiTokens`')) {
        $hash = (string)($params[':hash'] ?? $params['hash'] ?? '');
        return isset($TOKENS[$hash]) ? $rowOf('apiTokens', $TOKENS[$hash]) : [];
    }
    if (false !== strpos($sql, 'FROM `users`')) {
        $id = (int)($params[':id'] ?? $params['id'] ?? 0);
        return isset($USERS[$id])
            ? $rowOf('users', ['uId' => $id, 'uName' => 'u' . $id])
            : [];
    }
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        // getSetting() reads a list of key/value rows and memoizes them.
        $rows = [];
        if (false !== strpos($sql, 'FOG_API_TOKEN_MAX_DAYS')) {
            $rows[] = ['settingKey' => 'FOG_API_TOKEN_MAX_DAYS', 'settingValue' => $MAXDAYS];
        }
        return $rows;
    }
    return null;
};

// getSetting() memoizes per request; a scenario that changes the value must
// drop the memo first.
$forgetSettings = function () {
    $p = new \ReflectionProperty(\FOG\Base\FOGBase::class, '_settingsCache');
    $p->setAccessible(true);
    $p->setValue(null, []);
};
$forgetSettings();

$reset = function () {
    Authorization::resetCache();
    TokenScope::clear();
};

// ---------------------------------------------------------------------------
// 1. narrow(): the grammar.
// ---------------------------------------------------------------------------
$t->check(
    "owner '*' + scope 'host.*' => ['host.*']",
    ['host.*'] === Authorization::narrow(['*'], ['host.*'])
);
$t->check(
    "owner [host.view, image.*] + scope '*' => the owner list",
    ['host.view', 'image.*'] === Authorization::narrow(['host.view', 'image.*'], ['*'])
);
$t->check(
    "owner [host.*] + scope 'host.view' => ['host.view']",
    ['host.view'] === Authorization::narrow(['host.*'], ['host.view'])
);
$t->check(
    "owner [host.view] + scope 'host.*' => ['host.view']",
    ['host.view'] === Authorization::narrow(['host.view'], ['host.*'])
);
$t->check(
    "owner [host.view] + scope 'image.view' => []",
    [] === Authorization::narrow(['host.view'], ['image.view'])
);
$t->check(
    'scopes [] => [] (deny all)',
    [] === Authorization::narrow(['*'], [])
);

// ---------------------------------------------------------------------------
// 2. A role change narrows a token and never widens it.
// ---------------------------------------------------------------------------
$reset();
$PERMS = [1 => ['host.view', 'host.edit']];
TokenScope::bind(1, ['host.*']);
$t->check(
    'token host.* over [host.view, host.edit] holds both',
    ['host.view', 'host.edit'] === Authorization::getPermissions(1)
);
$reset();
$PERMS = [1 => ['host.view']];
TokenScope::bind(1, ['host.*']);
$t->check(
    'a role change that drops host.edit narrows the token too',
    ['host.view'] === Authorization::getPermissions(1)
);
$reset();
$PERMS = [1 => ['host.view', 'host.edit', 'image.edit']];
TokenScope::bind(1, ['host.*']);
$t->check(
    'a role change that adds image.edit does not widen the token',
    !in_array('image.edit', Authorization::getPermissions(1), true)
);

// ---------------------------------------------------------------------------
// 3. Binding: (a) the owner is narrowed, (b) another user is not, (c)
// impersonation answers the same with and without a token, (d) the cache
// holds the unnarrowed list.
// ---------------------------------------------------------------------------
$reset();
$PERMS = [
    1 => ['host.view', 'host.edit', 'impersonate.start', 'user.view'],
    2 => ['host.view', 'image.view'],
    3 => ['host.view'],
];
$USERS[3] = true;
TokenScope::bind(1, ['host.view']);
$t->check(
    '(a) bound token: getPermissions(owner) is the narrowed list',
    Authorization::getPermissions(1) === Authorization::narrow($PERMS[1], ['host.view'])
    && ['host.view'] === Authorization::getPermissions(1)
);
$t->check(
    '(b) same request: another user is not narrowed',
    ['host.view', 'image.view'] === Authorization::getPermissions(2)
);
TokenScope::clear();
$t->check(
    '(d) after clear(), the owner holds the full set (cache not poisoned)',
    ['host.view', 'host.edit', 'impersonate.start', 'user.view'] === Authorization::getPermissions(1)
);

// (c) Identity::refusalReason() for a target who is not the token's owner.
// The helper below needs the site scope memos reset, as the sibling test does.
$forget = function () {
    Authorization::resetCache();
    SiteScope::forgetCaches();
    $p = new \ReflectionProperty(SiteScope::class, '_sitesInUse');
    $p->setAccessible(true);
    $p->setValue(null, null);
};
$forget();
TokenScope::clear();
$without = Identity::refusalReason(1, 3);
$forget();
TokenScope::bind(2, ['host.view']);
$withOther = Identity::refusalReason(1, 3);
$t->check(
    "(c) impersonation: the answer is the same with a token bound to another user ('$without')",
    $without === $withOther
);
// A token bound to the REAL user (1) narrows user 1's own list, which is what
// refusalReason() asks about for the impersonator: it must then fail the
// impersonate.start check, because the token does not carry it. The target is
// still read unnarrowed.
$forget();
TokenScope::bind(1, ['host.view']);
$t->check(
    '(c) a token bound to the impersonator removes impersonate.start from the impersonator, not the target',
    '' !== Identity::refusalReason(1, 3)
);
TokenScope::clear();

// ---------------------------------------------------------------------------
// 4. D7: isUnrestricted(), and a grandfathered token.
// ---------------------------------------------------------------------------
$reset();
$PERMS = [1 => ['*']];
TokenScope::bind(1, ['host.*']);
$t->check("owner '*' with scope host.* is NOT unrestricted", false === Authorization::isUnrestricted(1));
$reset();
TokenScope::bind(1, ['*']);
$t->check("owner '*' with scope '*' IS unrestricted", true === Authorization::isUnrestricted(1));
$reset();
$PERMS = [1 => ['host.view', 'image.*']];
TokenScope::bind(1, null);
$t->check(
    'grandfathered (null scopes): getPermissions is unchanged',
    ['host.view', 'image.*'] === Authorization::getPermissions(1)
);
$reset();
$PERMS = [1 => ['*']];
TokenScope::bind(1, null);
$t->check('grandfathered: isUnrestricted is unchanged', true === Authorization::isUnrestricted(1));

// ---------------------------------------------------------------------------
// 5. generate(): the refusals.
// ---------------------------------------------------------------------------
$reset();
$PERMS = [1 => ['*'], 2 => ['host.view'], 5 => ['apitoken.create', 'user.view']];
$gen = function ($scopes, $issuer = null, $owner = 1) {
    return APIToken::generate($owner, 'n', $scopes, null, $issuer);
};
$t->check("scope 'host.fly' => INVALID_SCOPE", APIToken::INVALID_SCOPE === $gen(['host.fly']));
$t->check("scope [] => INVALID_SCOPE", APIToken::INVALID_SCOPE === $gen([]));
$t->check("scope 'nonode.view' => INVALID_SCOPE", APIToken::INVALID_SCOPE === $gen(['nonode.view']));
$t->check(
    'owner lacks the scope => SCOPE_NOT_HELD',
    APIToken::SCOPE_NOT_HELD === $gen(['image.view'], null, 2)
);
$t->check(
    "owner [host.view] asking 'host.*' => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(['host.*'], null, 2)
);

// Bound-token check.
$reset();
TokenScope::bind(1, ['host.view']);
$t->check(
    "bound ['host.view'], request ['host.*'] => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(['host.*'])
);
$t->check(
    "bound ['host.view'], request null (full) => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(null)
);
$check = new \ReflectionMethod(APIToken::class, '_checkScopes');
$check->setAccessible(true);
$t->check(
    "bound ['host.view'], request ['host.view'] is allowed",
    null === $check->invoke(null, 1, ['host.view'], null)
);

// #2737: the issuer.
$reset();
$t->check(
    "issuer [apitoken.create, user.view] issuing null for an owner with '*' => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(null, 5, 1)
);
$t->check(
    "issuer [apitoken.create, user.view] issuing ['host.view'] => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(['host.view'], 5, 1)
);
$PERMS[6] = ['*'];
$reset();
$t->check(
    "issuer '*' issuing null for an owner with '*' is allowed",
    null === $check->invoke(null, 1, null, 6)
);
$t->check(
    "issuer '*' issuing ['host.view'] is allowed",
    null === $check->invoke(null, 1, ['host.view'], 6)
);

// A full token for an owner holding 'host.*' nests the way impersonation
// does: an issuer holding every declared host action one by one covers it.
$hostActions = array_map('strval', (array)Authorization::registry()['host']);
$PERMS[7] = ['host.*'];
$PERMS[8] = array_map(function ($a) {
    return 'host.' . $a;
}, $hostActions);
$PERMS[9] = ['host.view'];
$reset();
$t->check(
    'the registry declares more than one host action',
    count($hostActions) > 1
);
$t->check(
    "issuer holding every declared host action issuing null for owner 'host.*' is allowed",
    null === $check->invoke(null, 7, null, 8)
);
$t->check(
    "issuer holding only host.view issuing null for owner 'host.*' => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $check->invoke(null, 7, null, 9)
);

// readOnlyScopes(): only view actions the owner holds.
$reset();
$PERMS = [1 => ['host.*', 'image.edit']];
$ro = APIToken::readOnlyScopes(1);
$t->check(
    'readOnlyScopes: host.view in, image.view out (owner holds only image.edit)',
    in_array('host.view', $ro, true) && !in_array('image.view', $ro, true)
);
TokenScope::bind(1, ['host.view']);
$t->check(
    'readOnlyScopes under a bound token is limited to what the token allows',
    ['host.view'] === APIToken::readOnlyScopes(1)
);
// Issued by another user: the list keeps only what the issuer also holds,
// so generate()'s issuer rule (#2737) trims it instead of refusing it.
$reset();
$PERMS = [1 => ['*'], 2 => ['host.view', 'apitoken.create']];
$t->check(
    'readOnlyScopes for an owner with * issued by a host.view holder => [host.view]',
    ['host.view'] === APIToken::readOnlyScopes(1, 2)
);
$t->check(
    'readOnlyScopes issued by the owner is not trimmed',
    count(APIToken::readOnlyScopes(1, 1)) > 1
);

// clientFullScopes(): everything an OAuth client may hold (ADR 0054 D3).
$reset();
$PERMS = [1 => ['host.*', 'image.view']];
$t->check(
    'clientFullScopes: owner with host.* and image.view => [host.*, image.view]',
    ['host.*', 'image.view'] === APIToken::clientFullScopes(1)
);
$PERMS = [1 => ['user.*']];
$reset();
$t->check(
    'clientFullScopes: owner with only user.* gets nothing',
    [] === APIToken::clientFullScopes(1)
);
$PERMS = [1 => ['host.*', 'image.*'], 2 => ['host.view', 'image.*']];
$reset();
$t->check(
    'clientFullScopes: an issuer narrower than the owner trims to the intersection',
    ['host.view', 'image.*'] === APIToken::clientFullScopes(1, 2)
);
$PERMS = [1 => ['*']];
$reset();
$all = APIToken::clientFullScopes(1);
$wholes = [];
foreach (array_keys(Authorization::registry()) as $node) {
    if (!APIToken::isScopeExcluded($node . '.*')) {
        $wholes[] = $node . '.*';
    }
}
sort($wholes, SORT_STRING);
$t->check(
    "clientFullScopes: owner with * gets every non-excluded node.* and nothing else",
    $wholes === $all && count($all) > 1
);
$t->check(
    'clientFullScopes: no credential-management node, and no *',
    [] === array_filter($all, function ($s) {
        return '*' === $s
            || 1 === preg_match('/^(user|usergroup|role|apitoken|oauthclient)\./', $s);
    })
);

// heldScopes(): forClient true drops the excluded nodes and '*', false keeps them.
$PERMS = [1 => ['*']];
$reset();
$heldClient = APIToken::heldScopes(1, null, true);
$heldToken = APIToken::heldScopes(1, null, false);
$t->check(
    'heldScopes forClient: no *, no credential-management node, host.view kept',
    !in_array('*', $heldClient, true)
    && !in_array('user.*', $heldClient, true)
    && !in_array('role.view', $heldClient, true)
    && in_array('host.view', $heldClient, true)
);
$t->check(
    'heldScopes not forClient: * and the credential-management nodes kept',
    in_array('*', $heldToken, true)
    && in_array('user.*', $heldToken, true)
    && in_array('role.view', $heldToken, true)
);
$PERMS = [1 => ['host.view'], 2 => ['*']];
$reset();
$t->check(
    'heldScopes: an owner holding host.view alone holds host.view, not host.*',
    ['host.view'] === APIToken::heldScopes(1)
);

// TokenIssueForm::clientScopesFor(): the posted mode becomes the list.
$PERMS = [1 => ['host.*', 'image.view', 'user.view']];
$reset();
$full = TokenIssueForm::clientScopesFor(1, 'full', []);
$t->check(
    'clientScopesFor full: the owner\'s non-excluded list',
    ['scopes' => ['host.*', 'image.view']] === $full
);
$ro = TokenIssueForm::clientScopesFor(1, 'readonly', []);
$t->check(
    'clientScopesFor readonly: view permissions only, excluded nodes out',
    ['scopes' => ['host.view', 'image.view']] === $ro
);
$PERMS = [1 => ['user.*']];
$reset();
$t->check(
    'clientScopesFor full with nothing a client may hold => error',
    isset(TokenIssueForm::clientScopesFor(1, 'full', [])['error'])
);
$t->check(
    'clientScopesFor readonly with nothing a client may view => error',
    isset(TokenIssueForm::clientScopesFor(1, 'readonly', [])['error'])
);
$t->check(
    'clientScopesFor with an unknown mode => error',
    isset(TokenIssueForm::clientScopesFor(1, 'bogus', ['host.view'])['error'])
);
$t->check(
    'clientScopesFor with an empty mode is custom: the picked list, trimmed',
    ['scopes' => ['host.view']] === TokenIssueForm::clientScopesFor(1, '', [' host.view ', ''])
);
$t->check(
    'clientScopesFor custom with an empty list => error',
    isset(TokenIssueForm::clientScopesFor(1, 'custom', ['', ' '])['error'])
);

// ---------------------------------------------------------------------------
// 6. Expiry through lookup().
// ---------------------------------------------------------------------------
$reset();
$mk = function ($token, array $over) use (&$TOKENS) {
    $TOKENS[APIToken::hashToken($token)] = $over + [
        'atID' => 9,
        'atUserID' => 1,
        'atName' => 't',
        'atHash' => APIToken::hashToken($token),
        'atEnabled' => '1',
        'atLastUsed' => '2000-01-01 00:00:00',
        'atScopes' => null,
        'atExpires' => null,
    ];
};
$past = date('Y-m-d H:i:s', time() - 86400);
$future = date('Y-m-d H:i:s', time() + 86400);
$mk('fog_past', ['atExpires' => $past]);
$mk('fog_disabled_past', ['atExpires' => $past, 'atEnabled' => '0']);
$mk('fog_future', ['atExpires' => $future, 'atScopes' => '["host.view"]']);
$mk('fog_never', []);
$mk('fog_badjson', ['atScopes' => '{not json']);
$reason = null;
$t->check('an expired token => null', null === APIToken::lookup('fog_past', $reason));
$t->check("the reason is 'expired'", 'expired' === $reason);
$t->check('disabled and expired => null', null === APIToken::lookup('fog_disabled_past', $reason));
$t->check("disabled and expired says 'invalid'", 'invalid' === $reason);
$t->check('an unknown token => null', null === APIToken::lookup('fog_nope', $reason));
$t->check("an unknown token says 'invalid'", 'invalid' === $reason);
$row = APIToken::lookup('fog_future', $reason);
$t->check('a future expiry => the row', $row instanceof APIToken && null === $reason);
$t->check('scopes() decodes the list', null !== $row && ['host.view'] === $row->scopes());
$row = APIToken::lookup('fog_never', $reason);
$t->check('no expiry and no scopes => the row, scopes() null', null !== $row && null === $row->scopes() && null === $row->expires());
$row = APIToken::lookup('fog_badjson', $reason);
$t->check('an unreadable scope list fails closed: scopes() is []', null !== $row && [] === $row->scopes());

// Expiry validation in generate().
$exp = new \ReflectionMethod(APIToken::class, '_checkExpiry');
$exp->setAccessible(true);
$t->check('a past expiry => INVALID_EXPIRY', APIToken::INVALID_EXPIRY === $exp->invoke(null, $past));
$t->check('a malformed expiry => INVALID_EXPIRY', APIToken::INVALID_EXPIRY === $exp->invoke(null, 'tomorrow'));
$t->check('a future expiry is kept', $future === $exp->invoke(null, $future));
$t->check('no expiry and no maximum => null', null === $exp->invoke(null, null));
$MAXDAYS = '7';
$forgetSettings();
$t->check(
    'a maximum of 7 days and no expiry => a stored expiry',
    null !== $exp->invoke(null, null) && APIToken::INVALID_EXPIRY !== $exp->invoke(null, null)
);
$far = date('Y-m-d H:i:s', time() + 30 * 86400);
$t->check('an expiry past the maximum => INVALID_EXPIRY', APIToken::INVALID_EXPIRY === $exp->invoke(null, $far));
// The form's last allowed day: 23:59:59 of today + 7 is later than now + 7
// days, so the form clamps that one day to the cap and generate() keeps it.
$lastDay = \FOG\Base\FOGBase::toDisplay('now')->modify('+7 days')->format('Y-m-d');
$dayAfter = \FOG\Base\FOGBase::toDisplay('now')->modify('+8 days')->format('Y-m-d');
$lastExpiry = \FOG\Util\TokenIssueForm::expiryOf($lastDay);
$t->check(
    'the form accepts the last day the maximum allows',
    null !== $lastExpiry && $lastExpiry === $exp->invoke(null, $lastExpiry)
);
$t->check(
    'the day after the maximum is still refused',
    APIToken::INVALID_EXPIRY === $exp->invoke(null, \FOG\Util\TokenIssueForm::expiryOf($dayAfter))
);
$MAXDAYS = '0';
$forgetSettings();

// ---------------------------------------------------------------------------
// 9. The agent node (ADR 0052 D10): a token may carry its scopes.
// ---------------------------------------------------------------------------
$reset();
$PERMS = [1 => ['*']];
foreach (['agent.enroll', 'agent.approve', 'agent.revoke', 'agent.*'] as $agentScope) {
    $res = $gen([$agentScope]);
    $t->check(
        "generate() accepts '$agentScope' for an owner with '*'",
        APIToken::INVALID_SCOPE !== $res && APIToken::SCOPE_NOT_HELD !== $res
        && null === $check->invoke(null, 1, [$agentScope], null)
    );
}
$t->check(
    "'agent.fly' => INVALID_SCOPE",
    APIToken::INVALID_SCOPE === $gen(['agent.fly'])
);
$PERMS = [2 => ['host.create']];
$reset();
$t->check(
    "an owner without agent.enroll asking 'agent.enroll' => SCOPE_NOT_HELD",
    APIToken::SCOPE_NOT_HELD === $gen(['agent.enroll'], null, 2)
);

$t->finish();
