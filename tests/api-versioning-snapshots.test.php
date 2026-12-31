<?php
/**
 * The unversioned REST routes are frozen, and /api/v1 differs from them only
 * by its error semantics (ADR 0050).
 *
 * Every case builds the REAL Route in a php-cgi child (tests/lib/api-route-cgi.php)
 * with a request line, headers and a body, and the parent reads the status, the
 * Content-Type and the body the client would see. The database is a fake that
 * answers the settings and one API user.
 *
 * WHAT IS PINNED:
 *
 *  - Every unversioned response is byte-identical (after the request id inside
 *    `instance` is normalized) to the golden in tests/fixtures/api-snapshots/.
 *    The goldens were captured with `--capture` on the Phase 2 tree BEFORE the
 *    versioning change, so they prove the unversioned contract did not move.
 *  - Every `/api/v1` success body equals the unversioned body, except a list,
 *    which has the v1 envelope (ADR 0050 section 9).
 *  - Every `/api/v1` error is application/problem+json, with the strict
 *    status where ADR 0049 rule 7 gives a different one.
 *
 * ONE golden was edited by hand after the capture: object-not-found.json. Its
 * `type` anchor moved from `#os.not_found` to `#class.not_found`, because the
 * problem-codes docs page has one shared anchor for every entity not-found
 * code. info-success.json and status-success.json got the new key
 * `apiVersions` (#4020). list-success.json was captured again (#2850).
 *
 * The OpenAPI document is excluded; it changes by design.
 *
 * Usage: php tests/api-versioning-snapshots.test.php
 *        php tests/api-versioning-snapshots.test.php --capture   (rewrites the goldens)
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$fixtureDir = __DIR__ . '/fixtures/api-snapshots';

/**
 * The requests. name => [method, path after the webroot, query, body, authed,
 * the status the v1 spelling must answer when it differs from the golden's].
 *
 * @return array
 */
function snapshotCases()
{
    return [
        'info-success' => ['GET', 'system/info', '', '', false, null],
        'status-success' => ['GET', 'system/status', '', '', false, null],
        'list-success' => ['GET', 'os', '', '', true, null],
        'unknown-route-404' => ['GET', 'nosuchroute', '', '', true, null],
        'wrong-verb-405' => ['POST', 'system/info', '', '{}', false, null],
        'no-credential-401' => ['GET', 'os', '', '', false, null],
        'bad-bearer-401' => ['GET', 'os', '', '', false, null],
        'filter-key-400' => ['GET', 'os', 'filter=' . rawurlencode(json_encode(['bogus' => 1])), '', true, null],
        'body-not-object-400' => ['POST', 'os', '', '[1,2]', true, null],
        'required-field' => ['POST', 'os', '', '{}', true, 422],
        'object-not-found' => ['GET', 'os/99999', '', '', true, null],
    ];
}

/**
 * Runs one case on one prefix.
 *
 * @param string $name   The case name.
 * @param string $prefix '' or 'api/v1/'.
 *
 * @return array status, type, body.
 */
function snapshotRun($name, $prefix)
{
    $cases = snapshotCases();
    list($method, $path, $query, $body, $authed) = $cases[$name];
    $env = [];
    if ('bad-bearer-401' === $name) {
        $env['HTTP_AUTHORIZATION'] = 'Bearer not-a-real-token';
    }
    $r = apiRouteRun(
        __FILE__,
        $method,
        '/fog/' . $prefix . $path . ('' === $query ? '' : '?' . $query),
        $body,
        $authed,
        $env
    );

    return ['status' => $r['status'], 'type' => $r['type'], 'body' => $r['body']];
}

if ('--capture' === ($argv[1] ?? '')) {
    @mkdir($fixtureDir, 0775, true);
    foreach (array_keys(snapshotCases()) as $name) {
        $a = snapshotRun($name, '');
        file_put_contents(
            $fixtureDir . '/' . $name . '.json',
            json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
        echo sprintf("%-22s %d %s\n", $name, $a['status'], $a['type']);
    }
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the snapshot cases did not run');
    $t->skip("no php-cgi binary");
}

foreach (snapshotCases() as $name => $case) {
    $goldenFile = $fixtureDir . '/' . $name . '.json';
    $golden = is_readable($goldenFile) ? json_decode((string)file_get_contents($goldenFile), true) : null;
    $t->check("$name: a golden exists", is_array($golden));
    if (!is_array($golden)) {
        continue;
    }
    $plain = snapshotRun($name, '');
    $t->check("$name: the unversioned answer is byte-identical to its golden", $plain === $golden);

    $v1 = snapshotRun($name, 'api/v1/');
    if ($golden['status'] < 300) {
        $t->check("$name: the v1 status is {$golden['status']} (got {$v1['status']})", $golden['status'] === $v1['status']);
        if ('list-success' === $name) {
            // The one v1 success body that differs: a list has the v1
            // envelope (ADR 0050 section 9, pinned in api-v1-golden.test.php).
            $plainRows = json_decode($golden['body'], true)['data'] ?? [];
            $v1Body = json_decode($v1['body'], true);
            $t->check(
                "$name: the v1 list is data, page, links with the unversioned rows",
                is_array($v1Body)
                    && ['data', 'page', 'links'] === array_keys($v1Body)
                    && array_column($plainRows, 'name') === array_column($v1Body['data'], 'name')
            );
            continue;
        }
        $t->check("$name: the v1 success body equals the unversioned body", $golden['body'] === $v1['body']);
        continue;
    }
    $want = null === $case[5] ? $golden['status'] : $case[5];
    $t->check("$name: the v1 status is $want (got {$v1['status']})", $want === $v1['status']);
    $t->check(
        "$name: the v1 error is application/problem+json (got {$v1['type']})",
        0 === strpos($v1['type'], 'application/problem+json')
    );
}

$t->finish();
