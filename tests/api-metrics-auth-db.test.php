<?php
/**
 * Only a token made for it reads GET /api/v1/system/metrics (ADR 0067 D2).
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php). It checks every row of the
 * table in D2, and that a scope of '*' or 'system.*', a token with no scope
 * list, and a session that comes with a valid token are all refused. It also
 * checks the headers of D1, that the body passes the output buffer whole, that
 * a scrape writes no audit row, and that no seeded name, address or token is
 * in the text.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-metrics-auth-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/prometheus-parser.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // Two spaces, which Initiator::sanitizeOutput() would collapse. The
    // buffer is the one commons/base.inc.php starts.
    define('FOG_VERSION', '1.9.0  two spaces');
    // Looked up when the buffer ends: the class is not loaded yet here, and
    // ob_start() with a callback it cannot find starts no buffer.
    ob_start(static function ($buffer) {
        return call_user_func(['Initiator', 'sanitizeOutput'], $buffer);
    });
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api metrics auth db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

const METRICS_URI = '/fog/api/v1/system/metrics';
const METRICS_TEXT = 'text/plain; version=0.0.4; charset=utf-8';
const METRICS_OPEN = 'application/openmetrics-text; version=1.0.0; charset=utf-8';

// Values that must never be in the text.
$canary = [
    'host name' => 'canaryhost', 'MAC' => '00:00:5e:00:53:7f', 'IP' => '192.0.2.77',
    'user name' => 'canaryuser', 'token name' => 'canarytoken'
];
$pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`, `hostIP`) VALUES (1, ?, ?)')->execute([$canary['host name'], $canary['IP']]);
$pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, ?, 1)')->execute([$canary['MAC']]);
$pdo->prepare('UPDATE `users` SET `uName` = ? WHERE `uId` = 1')->execute([$canary['user name']]);
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('one'), ('two'), ('three')");
// An OAuth client runs as an API-only user, so it gets user 2, by a role.
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 2');
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (2, 'metrics-reader')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, 'system.metrics.view')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 2)');
$pdo->exec(
    "INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`) "
    . "VALUES (1, 'metricsclient', '" . hash('sha256', 'x') . "', 2, 'metricsclient', '[\"system.*\"]')"
);
$issue = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atClientID`) VALUES (?, ?, ?, ?, ?, ?)'
);
foreach (
    [
        'fog_m_right' => [$canary['token name'], 1, '["system.metrics.view"]', null],
        'fog_m_more' => ['more', 1, '["host.view","system.metrics.view"]', null],
        'fog_m_wrong' => ['wrong', 1, '["host.view","system.export"]', null],
        'fog_m_star' => ['star', 1, '["*"]', null],
        'fog_m_node' => ['node', 1, '["system.*"]', null],
        'fog_m_full' => ['full', 1, null, null],
        'fog_m_off' => ['off', 0, '["system.metrics.view"]', null],
        'fog_m_client' => ['client', 1, '["system.metrics.view"]', 1],
        'fog_m_clientnode' => ['clientnode', 1, '["system.*"]', 1],
    ] as $token => list($name, $enabled, $scopes, $client)
) {
    $issue->execute([null === $client ? 1 : 2, $name, hash('sha256', $token), $enabled, $scopes, $client]);
}
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atExpires`) VALUES (1, ?, ?, 1, ?, ?)'
)->execute(['expired', hash('sha256', 'fog_m_expired'), '["system.metrics.view"]', date('Y-m-d H:i:s', time() - 86400)]);

$get = static function (array $env, $uri = METRICS_URI, $legacy = false, $method = 'GET') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, '', $env, $legacy);
};
$bearer = static function ($token) {
    return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
};
$code = static function ($r) {
    $body = json_decode($r['body'], true);

    return is_array($body) ? (string)($body['code'] ?? '') : '';
};
$auth = static function ($r) {
    return (string)($r['headers']['www-authenticate'] ?? '');
};
$scopeHeader = 'Bearer error="insufficient_scope", scope="system.metrics.view"';
$audits = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `auditLog`')->fetchColumn();
};

// ---- the tokens that may read it.
$before = $audits();
foreach (['fog_m_right' => 'the scope', 'fog_m_more' => 'the scope and another', 'fog_m_client' => 'the scope, from an OAuth client'] as $token => $what) {
    $r = $get($bearer($token));
    $t->check("a token with $what: 200, got {$r['status']} {$r['body']}", 200 === $r['status']);
    $t->check("a token with $what: the exact 0.0.4 type (got {$r['type']})", METRICS_TEXT === $r['type']);
}
$t->check('a scrape writes no audit row', $before === $audits());
foreach (['no-store' => 'cache-control', 'Accept' => 'vary'] as $want => $header) {
    $t->check("$header is $want (got " . ($r['headers'][$header] ?? 'none') . ')', $want === ($r['headers'][$header] ?? ''));
}
$t->check('there is no ETag', !isset($r['headers']['etag']));
$t->check('the rate limiter counted the token', isset($r['headers']['ratelimit']));

$text = $get($bearer('fog_m_right'));
$open = $get($bearer('fog_m_right') + ['HTTP_ACCEPT' => 'application/openmetrics-text;version=1.0.0;q=0.5,text/plain;version=0.0.4;q=0.3,*/*;q=0.2']);
$t->check('OpenMetrics on Accept: 200 and the exact type (got ' . $open['status'] . ' ' . $open['type'] . ')', 200 === $open['status'] && METRICS_OPEN === $open['type']);
foreach (['0.0.4' => [$text, false], 'OpenMetrics' => [$open, true]] as $format => list($r, $isOpen)) {
    try {
        $parsed = prometheusParse($r['body'], $isOpen);
        $error = '';
    } catch (\RuntimeException $e) {
        $parsed = [];
        $error = $e->getMessage();
    }
    $t->check("$format: the body parses ($error)", '' === $error);
    $info = $parsed['fog_build_info']['samples'][0] ?? ['labels' => [], 'value' => 0.0];
    $t->check("$format: fog_build_info is 1", 1.0 === $info['value']);
    $t->check(
        "$format: two spaces in a label value survive the output buffer (got " . json_encode($info['labels']) . ')',
        '1.9.0  two spaces' === ($info['labels']['version'] ?? '')
    );
    $t->check(
        "$format: the schema, the number of named steps in the database, and a PHP version",
        // The harness defines FOG_SCHEMA as 0.
        '0' === ($info['labels']['schema'] ?? '') && '3' === ($info['labels']['schema_steps'] ?? '')
        && 1 === preg_match('/^\d+\.\d+/', $info['labels']['php_version'] ?? '')
    );
    $t->check(
        // 1 when the php-cgi of this machine has APCu.
        "$format: fog_http_metrics_available is 1 with the request metrics and 0 without",
        (isset($parsed['fog_http_requests_total']) || isset($parsed['fog_http_requests']) ? 1.0 : 0.0)
        === ($parsed['fog_http_metrics_available']['samples'][0]['value'] ?? null)
    );
    $success = [];
    foreach ($parsed['fog_scrape_family_success']['samples'] ?? [] as $s) {
        $success[$s['labels']['family']] = $s['value'];
    }
    $t->check(
        "$format: fog_scrape_family_success is 1 for each family sent",
        array_fill_keys(
            [
                'fog_build_info', 'fog_tasks_active', 'fog_multicast_sessions_active', 'fog_storage_nodes',
                'fog_storage_group_free_bytes', 'fog_agents_checked_in', 'fog_webhook_deliveries',
                'fog_webhook_endpoints_paused', 'fog_api_rate_limited_requests', 'fog_api_failed_sign_ins',
                'fog_http_metrics_available'
            ],
            1.0
        ) === array_diff_key($success, ['fog_http_requests_total' => 1, 'fog_http_request_duration_seconds' => 1])
    );
    foreach ($canary + ['the token' => 'fog_m_right'] as $what => $value) {
        $t->check("$format: the $what is not in the text", false === stripos($r['raw'], $value));
    }
}

// A family that cannot be counted is left out, and the scrape is still 200.
$pdo->exec('ALTER TABLE `schemaNamedSteps` CHANGE `snsID` `gone` varchar(64) NOT NULL');
$r = $get($bearer('fog_m_right'));
$pdo->exec('ALTER TABLE `schemaNamedSteps` CHANGE `gone` `snsID` varchar(64) NOT NULL');
$t->check(
    'a family that fails is left out, its fog_scrape_family_success is 0, and the scrape is 200 (got ' . $r['status'] . ')',
    200 === $r['status'] && false === strpos($r['body'], '# TYPE fog_build_info ')
    && false !== strpos($r['body'], "\nfog_scrape_family_success{family=\"fog_build_info\"} 0\n")
);

// ---- 403: a token whose own list does not name the scope.
foreach (
    [
        'fog_m_wrong' => 'other scopes', 'fog_m_star' => '*', 'fog_m_node' => 'system.*',
        'fog_m_full' => 'no scope list', 'fog_m_clientnode' => 'system.*, from an OAuth client'
    ] as $token => $what
) {
    $r = $get($bearer($token));
    $t->check(
        "a token with $what: 403 auth.forbidden, got {$r['status']} " . $code($r),
        403 === $r['status'] && 'auth.forbidden' === $code($r)
    );
    $t->check("a token with $what: WWW-Authenticate names the scope (got " . $auth($r) . ')', $scopeHeader === $auth($r));
    $t->check("a token with $what: a problem document", 'application/problem+json' === $r['type']);
}
$denied = $pdo->query(
    "SELECT COUNT(*) FROM `auditLog` WHERE `alPermission` = 'system.metrics.view' AND `alOutcome` = 'denied'"
)->fetchColumn();
$t->check("each of the five refusals wrote one denied audit row (got $denied)", 5 === (int)$denied);

// ---- 403: the owner does not hold the permission.
foreach (['host.view', 'system.export,system.pki'] as $perms) {
    $r = $get($bearer('fog_m_right') + ['SNAP_PERMS' => $perms]);
    $t->check(
        "an owner with only $perms: 403 auth.forbidden and no scope named, got {$r['status']} " . $code($r) . ' ' . $auth($r),
        403 === $r['status'] && 'auth.forbidden' === $code($r) && '' === $auth($r)
    );
}
foreach (['system.*', 'system.metrics.view'] as $perms) {
    $r = $get($bearer('fog_m_right') + ['SNAP_PERMS' => $perms]);
    $t->check("an owner with $perms: 200, got {$r['status']}", 200 === $r['status']);
}

// ---- 401: signed in, but not by a Bearer token.
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')->execute([password_hash('metricspass', PASSWORD_BCRYPT)]);
$basic = [
    'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
    'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($canary['user name'] . ':metricspass'),
    'PHP_AUTH_USER' => $canary['user name'],
    'PHP_AUTH_PW' => 'metricspass'
];
// The control: this basic credential does sign in, so the 401 below is not a
// bad password.
$r = $get($basic, '/fog/api/v1/os/1');
$t->check('control: HTTP basic signs in on another route, got ' . $r['status'], 200 === $r['status']);
$session = ['SNAP_SESSION' => '1', 'HTTPS' => 'on'];
$r = $get($session, '/fog/api/v1/os/1');
$t->check('control: the session signs in on another route, got ' . $r['status'], 200 === $r['status']);
foreach (
    [
        'HTTP basic' => [$basic, false],
        'the legacy headers' => [[], true],
        'a session' => [$session, false],
        'a session with a valid Bearer token' => [$session + $bearer('fog_m_right'), false],
        'a session with a junk Bearer token' => [$session + $bearer('junk'), false],
    ] as $what => list($env, $legacy)
) {
    $r = $get($env, METRICS_URI, $legacy);
    $t->check(
        "$what: 401 auth.bearer_required, got {$r['status']} " . $code($r),
        401 === $r['status'] && 'auth.bearer_required' === $code($r) && 'Bearer' === $auth($r)
    );
}

// ---- 401: not signed in.
$wrong = ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($canary['user name'] . ':nope'), 'PHP_AUTH_PW' => 'nope'] + $basic;
foreach (
    [
        'no credential' => ['HTTPS' => 'on'],
        'a token that does not exist' => $bearer('fog_m_none'),
        'a disabled token' => $bearer('fog_m_off'),
        'an expired token' => $bearer('fog_m_expired'),
        'a bad password' => $wrong,
    ] as $what => $env
) {
    $r = $get($env);
    $t->check(
        "$what: 401 and no metrics, got {$r['status']} " . $code($r),
        401 === $r['status'] && 'auth.bearer_required' !== $code($r) && false === strpos($r['body'], 'fog_build_info')
    );
}

// ---- HEAD has the gate of GET, and no body.
$r = $get($bearer('fog_m_right'), METRICS_URI, false, 'HEAD');
$t->check(
    'HEAD with the right token: 200, the type and no body, got ' . $r['status'] . ' ' . $r['type'] . ' ' . strlen($r['body']),
    200 === $r['status'] && METRICS_TEXT === $r['type'] && '' === $r['body']
);
$r = $get(['HTTPS' => 'on'], METRICS_URI, false, 'HEAD');
$t->check('HEAD with no credential: 401, got ' . $r['status'], 401 === $r['status']);

// ---- an OAuth client that holds system.* (D2). A token it asks for with no
// scope carries system.*, which does not name the permission. It can ask for
// the narrower scope, and that token does name it.
foreach (['' => 403, '&scope=system.metrics.view' => 200] as $scope => $want) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/api/v1/oauth/token',
        'grant_type=client_credentials' . $scope,
        [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTPS' => 'on',
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('metricsclient:x')
        ],
        false
    );
    $issued = json_decode($r['body'], true);
    $what = '' === $scope ? 'no scope' : 'the narrower scope';
    $t->check(
        "an OAuth client asks for a token with $what: 200, got {$r['status']}, scope " . ($issued['scope'] ?? 'none'),
        200 === $r['status'] && ('' === $scope ? 'system.*' : 'system.metrics.view') === ($issued['scope'] ?? '')
    );
    $r = $get($bearer((string)($issued['access_token'] ?? 'none')));
    $t->check("...and that token: $want, got {$r['status']}", $want === $r['status']);
}

// ---- plain HTTP.
$r = $get($bearer('fog_m_right') + ['HTTPS' => '']);
$t->check('plain HTTP: 403 auth.tls_required, got ' . $r['status'] . ' ' . $code($r), 403 === $r['status'] && 'auth.tls_required' === $code($r));
$pdo->exec(
    'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
    . "VALUES ('FOG_API_ALLOW_HTTP', '', '1', 'API System') ON DUPLICATE KEY UPDATE `settingValue` = '1'"
);
$r = $get($bearer('fog_m_right') + ['HTTPS' => '']);
$t->check('plain HTTP with FOG_API_ALLOW_HTTP on: 200, got ' . $r['status'], 200 === $r['status']);

// ---- /api/v1 only, and GET only.
$r = $get($bearer('fog_m_right'), '/fog/system/metrics');
$t->check('the unversioned path: 404, got ' . $r['status'], 404 === $r['status'] && false === strpos($r['body'], 'fog_build_info'));
$r = $get($bearer('fog_m_right'), METRICS_URI, false, 'POST');
$t->check('POST: 405, got ' . $r['status'], 405 === $r['status']);

$t->finish();
