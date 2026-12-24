<?php
/**
 * The scopes the v2 document names for a list are the ones the router asks an
 * OAuth client for: with them the list is a 200, and without them a 403.
 *
 * tests/openapi-v2-names.test.php checks that every operation names them. This
 * asks the REAL router on a REAL database, with a token of a client.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-scopes-db.test.php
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

use FOG\Items\APIToken;

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 scopes: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the scopes of v2 were not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-scopes');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
// A client runs as an API-only user. The child gives user 2 every permission.
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 2');
$pdo->exec("INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`) VALUES (971, 'scopes', 'x', 2, 'scopes', '[\"host.*\"]')");
$insert = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atClientID`) VALUES (2, ?, ?, 1, ?, 971)');
$token = static function (array $scopes) use ($insert) {
    $name = 'fog_v2_scopes_' . md5(json_encode($scopes));
    static $made = [];
    if (!isset($made[$name])) {
        $made[$name] = $insert->execute([$name, hash('sha256', $name), json_encode($scopes)]);
    }

    return $name;
};
$get = static function ($path, $token) use ($db) {
    $r = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v2' . $path . '?limit=1', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $token], false);

    return $r['status'];
};

$doc = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v2/openapi', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false)['body'], true);
$lists = 0;
$nodes = [];
foreach ((array)($doc['paths'] ?? []) as $path => $item) {
    $operation = $item['get'] ?? [];
    if ('_List' !== substr((string)($operation['operationId'] ?? ''), -5)) {
        continue;
    }
    $lists++;
    $needed = $operation['security'][1]['clientCredentials'] ?? null;
    if (null === $needed) {
        // No client is ever issued that scope (ADR 0054 D3).
        $scope = (string)$operation['x-fog-permission'];
        $t->check("GET $path: no client can hold $scope", APIToken::SCOPE_EXCLUDED === APIToken::checkClientScopes(2, [$scope], 1));
        continue;
    }
    $status = $get($path, $token($needed));
    $t->check("GET $path with " . implode(' ', $needed) . ": 200, got $status", 200 === $status);
    // One refusal for each set of scopes is enough.
    if ($needed && !isset($nodes[json_encode($needed)])) {
        $nodes[json_encode($needed)] = true;
        $other = ['host.view'] === $needed ? 'printer.view' : 'host.view';
        $t->check("GET $path without it is a 403", 403 === $get($path, $token([$other])));
    }
}
$t->check("the lists were found: $lists", $lists > 40);

$t->finish();
