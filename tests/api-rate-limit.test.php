<?php
/**
 * The REST API rate limits (phase 4, item C).
 *
 * THE RISK. A bad Bearer token, fog-api-token, fog-user-token or password was
 * answered 401 with no counter, so credentials could be guessed without limit,
 * and nothing slowed a runaway client. The limiter adds three fixed-window
 * buckets. The risks in it are the mirror image: it sits in the authentication
 * path, so it must only ever refuse EARLIER and never let a request skip a
 * credential test; it must never throttle the fog-agent fleet or a person in
 * the web interface; and a broken limiter must never take the API down.
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), with real authentication.
 * The fleet model and the exemptions are in the docblock of
 * FOG\Router\RateLimit.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-rate-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/route-source.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api rate limit: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$setting = $pdo->prepare('UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = ?');
$set = static function (array $values) use ($setting) {
    foreach ($values as $key => $value) {
        $setting->execute([(string)$value, $key]);
    }
};
$reset = static function () use ($pdo, $set) {
    $pdo->exec('DELETE FROM `apiRateLimits`');
    $set(
        [
            'FOG_API_RATE_LIMIT_ENABLED' => 1,
            'FOG_API_RATE_LIMIT_PER_MINUTE' => 1200,
            'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => 300,
            'FOG_API_AUTH_FAIL_LIMIT' => 20,
            'FOG_API_AUTH_FAIL_WINDOW' => 300,
        ]
    );
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$rows = static function ($like) use ($count) {
    return $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE '$like'");
};
$audit = static function () use ($count) {
    return $count('SELECT COUNT(*) FROM `auditLog`');
};
// A window rolls over at a multiple of its length. Wait out the end of one so
// a sequence of requests never straddles it.
$align = static function ($window, $need) {
    $left = $window - (time() % $window);
    if ($left < $need) {
        sleep($left + 1);
    }
};
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
$ip = static function ($address) {
    return ['REMOTE_ADDR' => $address];
};
$get = static function ($uri, array $headers = [], $authed = true) use ($db) {
    return wsafeRequest(__FILE__, $db, 'GET', $uri, '', $headers, $authed);
};
$body = static function ($r) {
    return (array)json_decode($r['body'], true);
};

// ---- The principal bucket.
$reset();
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => 3]);
$align(60, 15);
$seen = [];
for ($i = 1; $i <= 3; $i++) {
    $seen[] = $get('/fog/os/1');
}
$t->check('three requests under a limit of 3 answer 200', [200, 200, 200] === array_column($seen, 'status'));
$t->check(
    'a limited success carries RateLimit-Policy "principal";q=3;w=60',
    '"principal";q=3;w=60' === ($seen[0]['headers']['ratelimit-policy'] ?? '')
);
$t->check(
    'RateLimit reports what is left: r=2, r=1, r=0',
    1 === preg_match('/^"principal";r=2;t=\d+$/', $seen[0]['headers']['ratelimit'] ?? '')
    && 1 === preg_match('/^"principal";r=1;t=\d+$/', $seen[1]['headers']['ratelimit'] ?? '')
    && 1 === preg_match('/^"principal";r=0;t=\d+$/', $seen[2]['headers']['ratelimit'] ?? '')
);
$r = $get('/fog/os/1');
$t->check('the fourth request answers 429', 429 === $r['status']);
$t->check('the 429 code is rate_limit.exceeded', 'rate_limit.exceeded' === ($body($r)['code'] ?? ''));
$t->check('the 429 is a problem document with the legacy error key', isset($body($r)['type'], $body($r)['title'], $body($r)['error']) && 429 === $body($r)['status']);
$t->check('the 429 carries Retry-After in whole seconds, 1 to 60', 1 === preg_match('/^\d+$/', $r['headers']['retry-after'] ?? '') && (int)$r['headers']['retry-after'] >= 1 && (int)$r['headers']['retry-after'] <= 60);
$t->check('the 429 carries both RateLimit headers', '"principal";q=3;w=60' === ($r['headers']['ratelimit-policy'] ?? '') && 1 === preg_match('/^"principal";r=0;t=\d+$/', $r['headers']['ratelimit'] ?? ''));
$t->check('the 429 ran nothing (no ETag, no object)', !isset($r['headers']['etag']) && false === strpos($r['body'], '"family"'));
$r = $get('/fog/api/v1/os/1');
$t->check('the v1 prefix is the same bucket and is a 429 problem+json', 429 === $r['status'] && 'application/problem+json' === $r['type']);

// A personal Bearer token is its owner, on every prefix.
$https = ['HTTPS' => 'on'];
foreach (['/fog/os/1', '/fog/api/v1/os/1', '/fog/api/v2/operating-systems/1'] as $uri) {
    $t->check("a personal token has the limit of its owner on $uri", 429 === $get($uri, $bearer + $https, false)['status']);
}
// Two tokens of one OAuth client are one principal, and not the user whom the
// client acts as. Another client of that user is another principal. The user
// has no role, so a counted request that is under the limit is a 403.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES (9, 'rate-robot', 'x', 1, 1)");
$pdo->exec("INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`) VALUES (7, 'rate7', 'x', 9, 'rate7', '[\"*\"]'), (8, 'rate8', 'x', 9, 'rate8', '[\"*\"]')");
$token = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atExpires`, `atClientID`) VALUES (9, ?, ?, 1, NOW() + INTERVAL 1 DAY, ?)');
foreach (['a' => 7, 'b' => 7, 'c' => 8] as $name => $client) {
    $token->execute(['rate-' . $name, hash('sha256', 'fog_rate_' . $name), $client]);
}
$as = static function ($name, $uri = '/fog/api/v2/operating-systems/1') use ($get, $https) {
    return $get($uri, ['HTTP_AUTHORIZATION' => 'Bearer fog_rate_' . $name] + $https, false)['status'];
};
$got = [$as('a'), $as('b'), $as('a', '/fog/os/1'), $as('b'), $as('a', '/fog/api/v1/os/1')];
$t->check('two tokens of one client share its three requests: ' . implode(' ', $got), [403, 403, 403, 429, 429] === $got);
$t->check('another client has its own bucket', 403 === $as('c'));
$r = wsafeRequest(
    __FILE__,
    $db,
    'GET',
    '/fog/os/1',
    '',
    ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken2')],
    false
);
$t->check('another user has its own bucket', 200 === $r['status']);
$t->check('the buckets are keyed on the user and on the client', 1 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` = 'p:u:1'") && 1 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` = 'p:c:7'") && 1 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` = 'p:c:8'") && 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE 'p:b:%'") && 1 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` = 'p:u:2'"));
$t->check('no key holds a token', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '%" . WSAFE_BEARER . "%'"));

// ---- A limit of 0, the switch, and a server with no settings.
$reset();
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => 0]);
$r1 = $get('/fog/os/1');
$r2 = $get('/fog/os/1');
$t->check('a limit of 0 turns the principal bucket off', 200 === $r1['status'] && 200 === $r2['status'] && !isset($r1['headers']['ratelimit']) && 0 === $rows('p:%'));
$reset();
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => 1, 'FOG_API_RATE_LIMIT_ENABLED' => 0]);
$r1 = $get('/fog/os/1');
$r2 = $get('/fog/os/1');
$t->check('the switch at 0 turns every limit off', 200 === $r1['status'] && 200 === $r2['status'] && 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));
$reset();
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` LIKE 'FOG_API_RATE%' OR `settingKey` LIKE 'FOG_API_AUTH%'");
$r = $get('/fog/os/1');
$t->check('a server whose schema step has not run has no limit', 200 === $r['status'] && !isset($r['headers']['ratelimit']) && 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));
foreach (
    [
        'FOG_API_RATE_LIMIT_ENABLED' => '1', 'FOG_API_RATE_LIMIT_PER_MINUTE' => '1200',
        'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => '300', 'FOG_API_AUTH_FAIL_LIMIT' => '20',
        'FOG_API_AUTH_FAIL_WINDOW' => '300',
    ] as $key => $value
) {
    $pdo->prepare("INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (?, '', ?, 'API System')")->execute([$key, $value]);
}
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => 'many']);
$r = $get('/fog/os/1');
$t->check('a setting that is not a number reads as its default', '"principal";q=1200;w=60' === ($r['headers']['ratelimit-policy'] ?? ''));

// ---- The anonymous bucket: a route that needs no sign-in, counted per IP.
$reset();
$set(['FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => 2]);
$align(60, 15);
$a = [$get('/fog/system/status', [], false), $get('/fog/system/status', [], false), $get('/fog/system/status', [], false)];
$t->check('two requests to system/status under a limit of 2 answer 200, the third 429', [200, 200, 429] === array_column($a, 'status'));
$t->check('the anonymous bucket is named "anonymous"', '"anonymous";q=2;w=60' === ($a[0]['headers']['ratelimit-policy'] ?? ''));
$t->check('the anonymous 429 is rate_limit.exceeded with Retry-After', 'rate_limit.exceeded' === ($body($a[2])['code'] ?? '') && isset($a[2]['headers']['retry-after']));
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/system/status', '', $ip('192.0.2.77'), false);
$t->check('another IP address has its own anonymous bucket', 200 === $r['status']);
$r = $get('/fog/os/1');
$t->check('the anonymous bucket does not limit a signed-in request', 200 === $r['status'] && '"principal";q=1200;w=60' === ($r['headers']['ratelimit-policy'] ?? ''));

// ---- Failed sign-ins: counted per IP, checked BEFORE a credential is tested.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 4, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$badBasic = [
    'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
    'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:wrong'),
];
$t->check('a bad Bearer token answers 401 and counts', 401 === $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false)['status'] && 1 === $rows('f:%'));
// An absent credential is a 401 but not an attempt: it writes no audit row and
// must not count (RouteAuth::_testToken says so). Four kinds of nothing; a bare
// Bearer header carries no token, so it is one of them.
$auditBefore = $audit();
$t->check('a bare Bearer header answers 401 and does not count', 401 === $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer'], false)['status'] && 1 === $rows('f:%'));
$t->check('a request with no credential answers 401 and does not count', 401 === $get('/fog/os/1', [], false)['status'] && 1 === $rows('f:%'));
$serverTokenOnly = ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken')];
$t->check('a request with only the correct server token answers 401 and does not count', 401 === $get('/fog/os/1', $serverTokenOnly, false)['status'] && 1 === $rows('f:%'));
$t->check('a request with an empty basic-auth header answers 401 and does not count', 401 === $get('/fog/os/1', $serverTokenOnly + ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(':')], false)['status'] && 1 === $rows('f:%'));
$t->check('the absent credentials wrote no audit row either (the rule they share)', $auditBefore === $audit());
$t->check(
    'a bad fog-api-token answers 401 and counts',
    401 === $get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('nope'), 'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken')], false)['status'] && 2 === $rows('f:%')
);
$t->check('a bad password answers 401 and counts', 401 === $get('/fog/os/1', $badBasic, false)['status'] && 3 === $rows('f:%'));
$t->check(
    'a good credential is not counted',
    200 === $get('/fog/os/1', $bearer, false)['status'] && 3 === $rows('f:%')
);
// The bucket is the address AND the identity, so the limit is reached by one
// identity failing four times: the bad Bearer token (one failure so far).
$res = [];
for ($i = 0; $i < 3; $i++) {
    $res[] = $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false)['status'];
}
$t->check('three more failures of that Bearer token answer 401 and reach the limit', [401, 401, 401] === $res && 6 === $rows('f:%'));
$auditBefore = $audit();
$r = $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$t->check('the identity at its limit answers 429, not 401', 429 === $r['status'] && 'rate_limit.auth_failures' === ($body($r)['code'] ?? ''));
$t->check('the auth_failures 429 carries Retry-After and the RateLimit headers', isset($r['headers']['retry-after']) && '"auth-failures";q=4;w=3600' === ($r['headers']['ratelimit-policy'] ?? ''));
$t->check('the blocked request did not test a credential: no audit row, no new failure', $auditBefore === $audit() && 6 === $rows('f:%'));
$r = $get('/fog/os/1', $bearer, false);
$t->check('ANOTHER identity (a correct Bearer token) from the same address is not refused', 200 === $r['status']);
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/os/1', '', ['HTTP_AUTHORIZATION' => 'Bearer nope'] + $ip('192.0.2.98'), false);
$t->check('the same identity from ANOTHER address is not refused (it is tested and answers 401)', 401 === $r['status'] && 'auth.token_invalid' === ($body($r)['code'] ?? ''));
$t->check('an IP that did not fail is not blocked', 200 === wsafeRequest(__FILE__, $db, 'GET', '/fog/os/1', '', $bearer + $ip('192.0.2.99'), false)['status']);
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/os/1', '', ['SNAP_SESSION' => '1'] + $ip('192.0.2.10'), false);
$t->check('a session request from the blocked IP is not affected', 200 === $r['status'] && !isset($r['headers']['ratelimit']));
$r = $get('/fog/system/status', [], false);
$t->check('a route that needs no sign-in is not a credential test, so the blocked IP can read it', 200 === $r['status']);

// A stale server fog-api-token behind one address blocks only that script. The
// stale value fails in _testToken as the identity api-token:stale and nothing
// else (the user token is never tested), so a caller of the same address that
// sends the correct server token is another identity and is not refused.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 2, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$stale = ['HTTP_FOG_API_TOKEN' => base64_encode('stale'), 'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken')];
$good = ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken')];
$t->check('a good credential is accepted before any failure', 200 === $get('/fog/os/1', $good, false)['status']);
$t->check('two stale-server-token requests answer 401', [401, 401] === [$get('/fog/os/1', $stale, false)['status'], $get('/fog/os/1', $stale, false)['status']]);
$r = $get('/fog/os/1', $stale, false);
$t->check('the third stale-server-token request answers 429', 429 === $r['status'] && 'rate_limit.auth_failures' === ($body($r)['code'] ?? ''));
$t->check('a caller with the CORRECT server token behind the same address is not refused', 200 === $get('/fog/os/1', $good, false)['status']);
$t->check('the stored key holds a hash, never a token', 0 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '%usertoken%' OR `rlKey` LIKE '%stale%'") && 1 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` REGEXP '^f:192\\\\.0\\\\.2\\\\.10:[0-9a-f]{32}$'"));

// A password is capped per address and account name. A CORRECT user token that
// carries a basic name whose bucket is full is refused (the gate reads every
// presented identity), and the same correct credential without that name is not.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 2, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$withName = $good + ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:wrong')];
$badName = ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:wrong')];
$t->check('two wrong passwords for one account answer 401', [401, 401] === [$get('/fog/os/1', $badName, false)['status'], $get('/fog/os/1', $badName, false)['status']]);
$r = $get('/fog/os/1', $withName, false);
$t->check('a correct user token that names that account is refused (the account bucket is full)', 429 === $r['status'] && 'rate_limit.auth_failures' === ($body($r)['code'] ?? ''));
$t->check('the same correct user token without the name is not refused', 200 === $get('/fog/os/1', $good, false)['status']);
// Each identity source has its own bucket, and none stores the raw value.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 50, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer zbearerz'], false);
$get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_FOG_USER_TOKEN' => base64_encode('zusertokenz')], false);
$get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('ZbasicuserZ:wrong')], false);
$get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('zapitokenz')], false);
$t->check('bearer, user token, basic user and api token are four buckets of one failure each', 4 === $count('SELECT COUNT(*) FROM `apiRateLimits`') && 4 === $rows('f:%') && 4 === $count('SELECT COUNT(DISTINCT `rlKey`) FROM `apiRateLimits`'));
$leak = 0;
foreach (['zbearerz', 'zusertokenz', 'basicuser', 'zapitokenz', 'bearer:', 'basic:', 'api-token:', 'user-token:'] as $needle) {
    $leak += $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE LOWER(`rlKey`) LIKE '%" . $needle . "%'");
}
$t->check('no key holds a credential, a user name or an identity prefix', 0 === $leak);
$t->check('every key is f:<ip>:<32 hex> and fits 191 characters', 4 === $count("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` REGEXP '^f:192\\\\.0\\\\.2\\\\.10:[0-9a-f]{32}$' AND CHAR_LENGTH(`rlKey`) <= 191"));
// The basic-auth name is matched without regard to case (users.uName is
// utf8mb3_general_ci), so its case variants are one bucket.
$get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('zBASICuserz:wrong')], false);
$get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('zbasicuserz:wrong')], false);
$t->check(
    'case variants of a basic-auth name land in one bucket (three failures in it, still four rows)',
    4 === $count('SELECT COUNT(*) FROM `apiRateLimits`') && 1 === $count('SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlCount` = 3')
);
// A basic-auth name is normalized from the header alone (no database lookup):
// trailing spaces dropped, case folded, and accents folded when intl is loaded.
// The uName lookup folds all three, so these spellings are ONE account and must
// be one bucket. A known and an unknown name behave the same (no oracle).
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 50, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$basicAs = static function ($name) use ($get) {
    return $get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($name . ':wrong')], false)['status'];
};
$spellings = ['snapshot', 'SNAPSHOT', 'snapshot ', 'SnapShot  '];
// The accent folds only where the intl extension exists (FOG does not require
// it). The test PHP and the php-cgi child are the same build; say so when skipped.
$accent = class_exists('Normalizer');
if ($accent) {
    $spellings[] = "snapsh\xc3\xb3t";
    $fold = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `uName` = 'snapsh\xc3\xb3t'")->fetchColumn();
    $t->check('the fixture database folds the accent variant onto the account', 1 === $fold);
} else {
    echo "NOTE accent variant skipped: the intl extension (Normalizer) is not loaded in this PHP\n";
}
$answers = [];
foreach ($spellings as $name) {
    $answers[] = $basicAs($name);
}
$t->check('the spellings of one account all answer 401', array_fill(0, count($spellings), 401) === $answers);
$t->check('the spellings of one account are ONE bucket with every failure', 1 === $count('SELECT COUNT(*) FROM `apiRateLimits`') && 1 === $count('SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlCount` = ' . count($spellings)));
$basicAs('nosuchuser');
$basicAs('NoSuchUser');
$basicAs('nosuchother');
$t->check('an unknown name: its case variants share a bucket, another name has its own', 3 === $count('SELECT COUNT(*) FROM `apiRateLimits`') && 1 === $count('SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlCount` = 2'));
$t->check('another account (second) is a bucket of its own', 401 === $basicAs('second') && 4 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));

// No account-existence oracle: a known and an unknown name both answer 401 until
// their own limit, then both 429. The answer depends on counts, never on a lookup.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 3, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$known = [];
$unknown = [];
for ($i = 0; $i < 4; $i++) {
    $known[] = $basicAs('snapshot');
    $unknown[] = $basicAs('nosuchuser');
}
$t->check('a known and an unknown name answer alike: 401, 401, 401, then 429', [401, 401, 401, 429] === $known && $known === $unknown);

// The exploit: a valid server token, a FRESH random user token on every request
// and the same account's wrong password. Each user token is a new bucket, but the
// password lands in the account's bucket, so the guesses stop at the limit.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 4, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$res = [];
for ($i = 0; $i < 6; $i++) {
    $res[] = $get('/fog/os/1', [
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_FOG_USER_TOKEN' => base64_encode('fresh-' . $i . '-' . bin2hex(random_bytes(8))),
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:guess' . $i),
    ], false)['status'];
}
$t->check('password guesses that carry a fresh user token each are refused at the limit: 401 x4, then 429 x2', [401, 401, 401, 401, 429, 429] === $res);
// A request that presents nothing is not an attempt: the gate checks nothing
// and nothing is counted, even at a limit of 1 (no identity, no bucket).
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 1, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$get('/fog/os/1', [], false);
$get('/fog/os/1', [], false);
$t->check('no identity: nothing is counted and the gate passes at a limit of 1', 401 === $get('/fog/os/1', [], false)['status'] && 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));

// A caller that presents no credential never fills the bucket, so it never
// reaches the 429 however often it asks (the limit is 2 here).
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 2, 'FOG_API_AUTH_FAIL_WINDOW' => 3600]);
$align(3600, 60);
$res = [];
for ($i = 0; $i < 6; $i++) {
    $res[] = $get('/fog/os/1', [], false);
}
$t->check('six requests with no credential all answer 401, none 429', [401, 401, 401, 401, 401, 401] === array_column($res, 'status'));
$t->check('six requests with no credential leave no failed sign-in row', 0 === $rows('f:%'));
$res = [];
for ($i = 0; $i < 6; $i++) {
    $res[] = $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer'], false);
}
$t->check('six bare Bearer headers all answer 401, none 429, and leave no failed sign-in row', [401, 401, 401, 401, 401, 401] === array_column($res, 'status') && 0 === $rows('f:%'));
$t->check('a correct credential from that IP still works, it was never blocked', 200 === $get('/fog/os/1', $bearer, false)['status']);
// Presented bad credentials still reach the 429 at the same limit.
$get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$t->check('two presented bad credentials at a limit of 2 block the third request of that identity', 429 === $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false)['status']);
$t->check('a request with no credential has no identity: the gate lets it through to its 401', 401 === $get('/fog/os/1', [], false)['status']);

// The window length is a setting and 0 turns the bucket off.
$reset();
$set(['FOG_API_AUTH_FAIL_LIMIT' => 0]);
for ($i = 0; $i < 4; $i++) {
    $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
}
$t->check('a failed sign-in limit of 0 counts nothing and blocks nothing', 0 === $rows('f:%') && 200 === $get('/fog/os/1', $bearer, false)['status']);

// A window of 0 does not disable anything: it reads as 1 second, so the
// failure is still counted. Only FOG_API_AUTH_FAIL_LIMIT=0 turns the limit off.
$reset();
$set(['FOG_API_AUTH_FAIL_WINDOW' => 0]);
$get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$t->check('a failed sign-in window of 0 still counts the failure (it reads as 1 second)', 1 === $rows('f:%'));

// ---- Never counted: a session and /agent/v1/.
$reset();
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => 1, 'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => 1, 'FOG_API_AUTH_FAIL_LIMIT' => 1]);
$res = [];
for ($i = 0; $i < 4; $i++) {
    $res[] = wsafeRequest(__FILE__, $db, 'GET', '/fog/os/1', '', ['SNAP_SESSION' => '1'], false);
}
$t->check('session requests are never limited (4 of 4 answer 200)', [200, 200, 200, 200] === array_column($res, 'status'));
$t->check('session requests carry no RateLimit header and leave no row', !isset($res[0]['headers']['ratelimit']) && 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));
// The same person on a route that needs no sign-in: the anonymous bucket (limit
// 1 here) must not count a session either.
$res = [];
for ($i = 0; $i < 4; $i++) {
    $res[] = wsafeRequest(__FILE__, $db, 'GET', '/fog/system/status', '', ['SNAP_SESSION' => '1'], false);
}
$t->check('session requests to a route that needs no sign-in are never limited (4 of 4 answer 200)', [200, 200, 200, 200] === array_column($res, 'status'));
$t->check('and they leave no anonymous row', !isset($res[0]['headers']['ratelimit']) && 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));
$res = [];
for ($i = 0; $i < 4; $i++) {
    $res[] = wsafeRequest(__FILE__, $db, 'POST', '/fog/agent/v1/poll', '{}', [], false);
}
$t->check('/agent/v1/ requests are never limited (4 of 4 answer the agent 401)', [401, 401, 401, 401] === array_column($res, 'status'));
$t->check('/agent/v1/ answers keep the agent body and carry no RateLimit header', 'unauthorized' === ($body($res[3])['status'] ?? '') && !isset($res[3]['headers']['ratelimit']));
$t->check('/agent/v1/ requests leave no row, not even a failed sign-in', 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`'));
$res = [];
for ($i = 0; $i < 3; $i++) {
    $res[] = wsafeRequest(__FILE__, $db, 'GET', '/fog/agent/v1/enroll', '', [], false);
}
$t->check('the unauthenticated agent enroll route is never limited', 0 === $count('SELECT COUNT(*) FROM `apiRateLimits`') && !in_array(429, array_column($res, 'status'), true));
// A path that only CONTAINS the agent segment is a REST route, and counts.
$reset();
$r = $get('/fog/host/list/agent/v1/x', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$t->check('a path that merely contains /agent/v1/ is not exempt', 401 === $r['status'] && 1 === $rows('f:%'));

// ---- A limiter that cannot work fails open, with one log line.
$reset();
$pdo->exec('RENAME TABLE `apiRateLimits` TO `apiRateLimits_hidden`');
$r = $get('/fog/os/1');
$lines = preg_match_all('/FOG API: rate limiter unavailable/', $r['log']);
$t->check('a missing table: the request is answered 200', 200 === $r['status'] && !isset($r['headers']['ratelimit']));
$t->check('a missing table: exactly one log line (' . $lines . ')', 1 === $lines);
$r = $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false);
$t->check('a missing table: a bad credential still answers 401', 401 === $r['status'] && 'auth.token_invalid' === ($body($r)['code'] ?? ''));
$r = $get('/fog/os/1', [], false);
$t->check('a missing table: no credential still answers 401', 401 === $r['status']);
$r = $get('/fog/system/status', [], false);
$t->check('a missing table: a route that needs no sign-in answers 200', 200 === $r['status']);
$pdo->exec('RENAME TABLE `apiRateLimits_hidden` TO `apiRateLimits`');

// ---- SECURITY: the limiter only refuses earlier. It never authenticates.
$reset();
$t->check('under every limit a wrong Bearer token is still 401', 401 === $get('/fog/os/1', ['HTTP_AUTHORIZATION' => 'Bearer nope'], false)['status']);
$t->check('under every limit a wrong fog-user-token is still 401', 401 === $get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('servertoken'), 'HTTP_FOG_USER_TOKEN' => base64_encode('nope')], false)['status']);
$t->check('under every limit a wrong fog-api-token is still 401', 401 === $get('/fog/os/1', ['HTTP_FOG_API_TOKEN' => base64_encode('nope'), 'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken')], false)['status']);
$t->check('an anonymous request is still 401 and reads no object', 401 === $get('/fog/os/1', [], false)['status']);
// The parent has no FOG autoloader, so read the signatures from the source.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/RateLimit.php');
$void = true;
foreach (['countPrincipal', 'countAnonymous', 'refuseBlockedSource', 'authFailed'] as $method) {
    // The Router classes declare no return types; the contract is the
    // docblock, and a body that returns nothing.
    $void = $void && 1 === preg_match('/@return void\s*\*\/\s*public static function ' . $method . '\(/', $source);
}
$t->check('every limiter gate is documented @return void: none can report "authenticated"', $void);
$t->check('the limiter never binds or reads the acting user', 1 !== preg_match('/FOGUser/', $source));
$route = fogRouteSource();
$check = strpos($route, 'RateLimit::refuseBlockedSource(');
$tests = strpos($route, 'if (!self::_testBearer())');
$t->check('the failed-sign-in check sits before the first credential test', false !== $check && false !== $tests && $check < $tests);

$t->finish();
