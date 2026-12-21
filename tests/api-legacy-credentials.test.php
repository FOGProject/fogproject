<?php
/**
 * Basic auth and the legacy token pair are deprecated, and refusable (#3216).
 *
 * - A request that presents Basic auth, fog-api-token or fog-user-token gets
 *   `Deprecation: @1797811200` and a Link rel="deprecation" to the page that
 *   names the replacement, whether the credential works or not.
 * - FOG_API_REFUSE_LEGACY_AUTH exactly '1' answers 401 auth.legacy_refused
 *   on both prefixes, before any credential is looked up: no token lookup,
 *   no audit row, no failed sign-in count.
 * - Off (the default, or any other value) changes no answer.
 * - A Bearer token and a request that presents nothing are untouched.
 *
 * Usage: php tests/api-legacy-credentials.test.php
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

require_once __DIR__ . '/lib/route-request-child.php';

if (routeChildIsChild()) {
    routeRunChild('api-legacy-credentials');
    exit(0);
}

$t = new FogChecks();
routeChildAvailable($t);

$tls = ['HTTPS' => 'on', 'REMOTE_ADDR' => '192.168.102.20'];
$basic = ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('fog:password')];
$userToken = ['HTTP_FOG_USER_TOKEN' => base64_encode('nottheusertoken')];
$apiToken = ['HTTP_FOG_API_TOKEN' => base64_encode('test')];
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer fog_notarealtoken'];
$on = ['FOG_API_REFUSE_LEGACY_AUTH' => '1'];
$dep = 'Deprecation: @1797811200';
$link = 'Link: <https://docs.fogproject.org/en/latest/1.6/kb/integrations/api#bearer-token-recommended>; rel="deprecation"';
$refused = '"code":"auth.legacy_refused"';
$run = static function (array $settings, array $server, $uri) {
    return routeChild(__FILE__, $settings, $server, $uri);
};

// Off: each legacy credential is judged as before, and carries the signal.
foreach (
    [
        'Basic auth' => $basic,
        'fog-user-token' => $userToken,
        'fog-api-token alone' => $apiToken,
        'the token pair' => $apiToken + $userToken,
    ] as $label => $cred
) {
    foreach (['/fog/api/v1/host', '/fog/host'] as $uri) {
        list($code, , $body, $headers, $sql) = $run([], $tls + $cred, $uri);
        $t->check(
            "off, $label, $uri: judged as before, not refused (got $code $body)",
            401 === $code && false === strpos($body, $refused)
        );
        if ('the token pair' === $label) {
            // The control: the pair passes the server token and reaches the
            // users table, so an empty list below is not a blind counter.
            $t->check(
                "control: off, $label, $uri: the user token was looked up",
                [] !== routeChildCredentialStatements($sql)
            );
        }
        $t->check("off, $label, $uri: Deprecation header", false !== strpos($headers, $dep));
        $t->check("off, $label, $uri: Link to the replacement", false !== strpos($headers, $link));
    }
}

// On: refused, before any lookup, on both prefixes.
foreach (
    [
        'Basic auth' => $basic,
        'fog-user-token' => $userToken,
        'fog-api-token alone' => $apiToken,
    ] as $label => $cred
) {
    foreach (['/fog/api/v1/host', '/fog/host'] as $uri) {
        list($code, , $body, $headers, $sql) = $run($on, $tls + $cred, $uri);
        $creds = routeChildCredentialStatements($sql);
        $t->check("on, $label, $uri: 401 auth.legacy_refused (got $code $body)", 401 === $code && false !== strpos($body, $refused));
        $t->check("on, $label, $uri: no credential, audit or rate-limit statement (" . implode(' | ', $creds) . ')', [] === $creds);
        $t->check("on, $label, $uri: Deprecation and Link still sent", false !== strpos($headers, $dep) && false !== strpos($headers, $link));
    }
}
list(, , $body, $headers) = $run($on, $tls + $basic, '/fog/api/v1/host');
$t->check('the v1 refusal is a problem document', false !== strpos($body, '"type":"') && false !== stripos($headers, 'application/problem+json'));
$t->check('the refusal names both replacements', false !== strpos($body, 'Bearer') && false !== strpos($body, 'oauth/token'));

// Only exactly '1' turns it on.
foreach (['0', '', 'yes', 'true', '2'] as $value) {
    list($code, , $body) = $run(['FOG_API_REFUSE_LEGACY_AUTH' => $value], $tls + $basic, '/fog/api/v1/host');
    $t->check("FOG_API_REFUSE_LEGACY_AUTH='$value' does not refuse (got $code)", false === strpos($body, $refused));
}

// A Bearer token is not a legacy credential, even beside a legacy header:
// the Bearer scheme decides the request and the legacy headers are ignored.
list($code, , $body, $headers) = $run($on, $tls + $bearer, '/fog/api/v1/host');
$t->check("on, Bearer: judged as a Bearer token (got $code $body)", 401 === $code && false !== strpos($body, 'auth.token_invalid'));
$t->check('on, Bearer: no legacy Deprecation', false === strpos($headers, $dep));
list($code, , $body, $headers) = $run($on, $tls + $bearer + $userToken, '/fog/api/v1/host');
$t->check("on, Bearer + fog-user-token: the Bearer decides (got $code $body)", false !== strpos($body, 'auth.token_invalid'));

// Nothing presented: the usual 401, no signal.
list($code, , $body, $headers) = $run($on, $tls, '/fog/api/v1/host');
$t->check("on, nothing presented: auth.unauthenticated (got $code $body)", 401 === $code && false !== strpos($body, 'auth.unauthenticated'));
$t->check('nothing presented: no legacy Deprecation', false === strpos($headers, $dep));

// A public route tests no credential, so it neither signals nor refuses.
list($code, , $body, $headers) = $run($on, $tls + $basic, '/fog/api/v1/system/status');
$t->check("on, Basic on a public route: not refused (got $code)", false === strpos($body, $refused));

// The second legacy caller, export(), goes through _testToken() too.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Route.php');
$t->check(
    '_testToken() runs the gate before it reads a header',
    1 === preg_match('/function _testToken\(\)\s*\{[^}]*?self::_legacyCredentialGate\(\);\s*\$passtoken/s', $src)
);

$t->finish();
