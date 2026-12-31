<?php
/**
 * Every 401 of /api/v1 and /api/v2 has a WWW-Authenticate: Bearer header, with
 * error="invalid_token" when a Bearer token was sent and refused (RFC 6750
 * section 3), through the REAL router on a REAL database.
 *
 * The unversioned routes are frozen: they send it for an expired token only.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-challenge-db.test.php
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

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api challenge: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the 401 challenge was not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atExpires`) VALUES (1, ?, ?, ?, ?)'
)->execute(['old', hash('sha256', 'fog_challenge_old'), 1, '2020-01-01 00:00:00']);
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 0)'
)->execute(['off', hash('sha256', 'fog_challenge_off')]);

$bare = 'Bearer';
$invalid = 'Bearer error="invalid_token", error_description="The access token is not valid"';
$expired = 'Bearer error="invalid_token", error_description="The access token expired"';
$pair = ['HTTP_FOG_API_TOKEN' => base64_encode('wrong'), 'HTTP_FOG_USER_TOKEN' => base64_encode('wrong')];
// case => [headers, the challenge of a versioned prefix, of an unversioned route]
$cases = [
    'no credential' => [[], $bare, null],
    'an empty Bearer' => [['HTTP_AUTHORIZATION' => 'Bearer '], $bare, null],
    'an unknown token' => [['HTTP_AUTHORIZATION' => 'Bearer fog_no_such'], $invalid, null],
    'a disabled token' => [['HTTP_AUTHORIZATION' => 'Bearer fog_challenge_off'], $invalid, null],
    'an expired token' => [['HTTP_AUTHORIZATION' => 'Bearer fog_challenge_old'], $expired, $expired],
    'a wrong legacy pair' => [$pair, $bare, null],
    'a wrong password' => [['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:no')], $bare, null],
];
foreach ($cases as $name => list($headers, $versioned, $frozen)) {
    foreach (['/fog/api/v1/os/1' => $versioned, '/fog/api/v2/operating-systems/1' => $versioned, '/fog/os/1' => $frozen] as $uri => $want) {
        $r = wsafeRequest(__FILE__, $db, 'GET', $uri, '', $headers + ['HTTPS' => 'on'], false);
        $got = $r['headers']['www-authenticate'] ?? null;
        $t->check("$name on $uri: 401 with " . var_export($want, true) . ', got ' . $r['status'] . ' ' . var_export($got, true), 401 === $r['status'] && $want === $got);
    }
}
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v2/operating-systems/1', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'HTTPS' => 'on'], false);
$t->check('a 200 has no challenge', 200 === $r['status'] && !isset($r['headers']['www-authenticate']));

$t->finish();
