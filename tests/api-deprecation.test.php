<?php
/**
 * A column-spelled body key draws the deprecation headers and one log line
 * (ADR 0050 section 6), and the Link header of Deprecation coexists with the
 * pagination Link.
 *
 * Each case runs the real Route in a php-cgi child (tests/lib/api-route-cgi.php).
 * The os class has the property `name` and the column `osName`.
 *
 * WHAT IS PINNED:
 *
 *  - A create and an update whose body carries `osName` send
 *    `Deprecation: @1796860800` and a Link with rel="deprecation", on BOTH
 *    prefixes, and log one `FOG API deprecated <request id> ...` line with the
 *    user name, the method and the path.
 *  - A body with only the property name sends neither header and no line.
 *  - The column-spelled field is still ignored: the update leaves the name.
 *  - Deprecation::signal() sends Sunset only when a date is given, signals an
 *    item once per request, and its Link is appended to the pagination Link
 *    in either order.
 *
 * Usage: php tests/api-deprecation.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the deprecation cases did not run');
    $t->skip("no php-cgi binary");
}

/**
 * The Link header lines of a raw CGI answer.
 *
 * @param array $r The answer.
 *
 * @return array
 */
function deprecationLinkLines($r)
{
    preg_match_all('/^Link: (.*)$/mi', (string)$r['raw'], $m);

    return $m[1];
}

foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $base => $label) {
    // Over HTTPS: plain HTTP adds the unversioned transport deprecation
    // (tests/api-tls-required.test.php), which is not what this file tests.
    $env = ['SNAP_OS_ROW' => '1', 'HTTPS' => 'on'];
    $r = apiRouteRun(__FILE__, 'PUT', $base . '/os/1', '{"osName":"changed"}', true, $env);
    $t->check("$label update with a column key: Deprecation header", '@1796860800' === ($r['headers']['deprecation'] ?? null));
    $t->check("$label update with a column key: no Sunset", !isset($r['headers']['sunset']));
    $lines = deprecationLinkLines($r);
    $t->check(
        "$label update with a column key: Link rel=deprecation to the versioning page",
        1 === count(preg_grep('/api-versioning#column-names>; rel="deprecation"/', $lines))
    );
    $t->check("$label update with a column key: one log line", 1 === preg_match_all('/FOG API deprecated .*: column-name body keys/', $r['log']));
    $t->check(
        "$label update log line names request id, user, method, path and item",
        1 === preg_match(
            '#FOG API deprecated [0-9a-f]{32} snapshot \S+ PUT ' . preg_quote($base, '#') . '/os/1: column-name body keys: osName#',
            $r['log']
        )
    );
    $t->check("$label update with a column key: the field is still ignored", false !== strpos($r['body'], '"name":"before"'));

    // The harness signs in with the legacy token pair, which draws its own
    // signal (#3216, tests/api-legacy-credentials.test.php). These checks
    // read the column-key signal only: its date, its Link and its log item.
    $clean = apiRouteRun(__FILE__, 'PUT', $base . '/os/1', '{"name":"changed"}', true, $env);
    $t->check("$label update with a property key: no column-key Deprecation date", '@1796860800' !== ($clean['headers']['deprecation'] ?? null));
    $t->check("$label update with a property key: no column-key Link", [] === preg_grep('/api-versioning#column-names/', deprecationLinkLines($clean)));
    $t->check("$label update with a property key: no column-key log line", false === strpos($clean['log'], 'column-name body keys'));

    $c = apiRouteRun(__FILE__, 'POST', $base . '/os', '{"name":"n","osName":"c"}', true, ['HTTPS' => 'on']);
    $t->check("$label create with a column key: Deprecation header", '@1796860800' === ($c['headers']['deprecation'] ?? null));
    $t->check("$label create with a column key: one log line", 1 === preg_match_all('/FOG API deprecated .* POST .*: column-name body keys/', $c['log']));
    $cc = apiRouteRun(__FILE__, 'POST', $base . '/os', '{"name":"n"}', true, ['HTTPS' => 'on']);
    $t->check("$label create with a property key: no column-key Deprecation date", '@1796860800' !== ($cc['headers']['deprecation'] ?? null));
}

// The helper itself, with no route.
$first = apiRouteRun(__FILE__, 'GET', '/fog/os', '', false, ['SNAP_SCENARIO' => 'link-deprecation-first']);
$t->check('Sunset is sent when a date is given', 'Sun, 01 Nov 2027 00:00:00 GMT' === ($first['headers']['sunset'] ?? null));
$lines = deprecationLinkLines($first);
$t->check('Deprecation first: both Link headers are sent (got ' . count($lines) . ')', 2 === count($lines));
$t->check('Deprecation first: the pagination Link is one of them', false !== strpos(implode('|', $lines), 'rel="next"'));
$t->check('Deprecation first: the deprecation Link is one of them', false !== strpos(implode('|', $lines), 'rel="deprecation"'));
$t->check('an item is logged once per request', 1 === preg_match_all('/FOG API deprecated /', $first['log']));
$t->check('no user: the principal is anonymous', false !== strpos($first['log'], ' anonymous '));
$second = apiRouteRun(__FILE__, 'GET', '/fog/os', '', false, ['SNAP_SCENARIO' => 'link-pagination-first']);
$lines = deprecationLinkLines($second);
$t->check('Pagination first: both Link headers are sent (got ' . count($lines) . ')', 2 === count($lines));
$t->check('no Sunset without a date', !isset($second['headers']['sunset']));

$t->finish();
