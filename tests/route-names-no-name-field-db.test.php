<?php
/**
 * GET /{class}/names on a class with no `name` field (scorecard row 40).
 *
 * Route::names() read databaseFields['name'] without a test. A class without
 * one logged `Undefined array key "name"` and ran a query on an empty column
 * that failed, and the route answered {"data": []}. The unversioned route is
 * frozen, so the answer stays what it was: status 200, the JSON content type,
 * and the exact body {"data":[]}. Only the warning and the failed query go.
 *
 * Driven through the real router (a php-cgi child) against a real scratch
 * database, on both prefixes. `groupassociation` has no `name` field. The
 * control is `group`, which has one: its answer is unchanged by the fix.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/route-names-no-name-field-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP route names no name field: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) VALUES (5, 'control', '')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 5)');

foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    $r = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/groupassociation/names');
    $t->check("$label: a class with no name field answers 200", 200 === $r['status']);
    $t->check("$label: and the exact body {\"data\":[]}", '{"data":[]}' === $r['body']);
    $t->check("$label: as JSON", 0 === strpos($r['type'], 'application/json'));
    // PHP's own diagnostics. FOG's "FOG API deprecated ..." line (#3216) is
    // an intended notice to the admin, not a PHP warning.
    $t->check("$label: with no warning in the log", 1 !== preg_match('/Undefined|PHP (Warning|Notice|Deprecated)/i', $r['log']));
    $t->check("$label: and no query error in the log", 1 !== preg_match('/SQL|syntax|query/i', $r['log']));

    // A refused filter is still refused first. _refuseOperators() turns an
    // operator map into RouteProblem::invalid(): 400 and code validation.invalid, which
    // is what origin/dev-branch answers on this route (the early return for a
    // missing name column must not run ahead of that check). The versioned
    // prefix is strict, and Problem::build() turns a 400 validation.* into
    // 422 there (ADR 0049 rule 7); the code stays.
    $refusedStatus = '/fog' === $prefix ? 400 : 422;
    $f = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/groupassociation/names?filter=' . rawurlencode('hostID[gte]=1'));
    $problem = json_decode($f['body'], true);
    $t->check("$label: an operator filter on a no-name class answers $refusedStatus", $refusedStatus === $f['status']);
    $t->check("$label: with code validation.invalid", 'validation.invalid' === ($problem['code'] ?? null));
    $t->check("$label: and the refusal message, not an empty list", false !== strpos((string)($problem['error'] ?? ''), 'not supported on this route'));

    $c = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/group/names');
    $body = json_decode($c['body'], true);
    $t->check("$label: the control class still lists id and name", 200 === $c['status'] && [['id' => 5, 'name' => 'control']] === ($body['data'] ?? null));
}

$t->finish();
