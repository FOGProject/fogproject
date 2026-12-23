<?php
/**
 * An alias spelling of a route is deprecated and still answers (#3216).
 *
 * Each alias gets one Link rel="successor-version", to its canonical path
 * under /api/v1 on either prefix, the Deprecation header, and one
 * `FOG API deprecated ... alias path` log line. The canonical spelling gets
 * none of them. The answer itself is not part of this test: the signal is
 * sent before the handler runs.
 *
 * Each case runs the real Route in a php-cgi child (tests/lib/api-route-cgi.php),
 * signed in with the harness's legacy token pair over HTTPS. That pair has a
 * signal of its own (tests/api-legacy-credentials.test.php), so these checks
 * read the alias Link and the alias log item, not the Deprecation date.
 *
 * Usage: php tests/api-duplicate-paths.test.php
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

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the alias cases did not run');
    $t->skip('no php-cgi binary');
}

/**
 * The successor-version Link targets of a raw CGI answer.
 *
 * @param array $r The answer.
 *
 * @return string[]
 */
function aliasSuccessors(array $r)
{
    preg_match_all('/^Link: <([^>]*)>; rel="successor-version"/mi', (string)$r['raw'], $m);
    return $m[1];
}

$env = ['SNAP_OS_ROW' => '1', 'HTTPS' => 'on'];
// [method, path after the prefix, canonical path after the prefix or null]
$cases = [
    ['POST', '/os/create', '/os'],
    ['POST', '/os/new', '/os'],
    ['POST', '/os', null],
    ['PUT', '/os/1/update', '/os/1'],
    ['PATCH', '/os/1/edit', '/os/1'],
    ['PUT', '/os/1', null],
    ['DELETE', '/os/1/delete', '/os/1'],
    ['DELETE', '/os/1/remove', '/os/1'],
    ['GET', '/os/list', '/os'],
    ['GET', '/os/all', '/os'],
    ['GET', '/os/list/name=Windows', '/os'],
    ['GET', '/os', null],
    ['GET', '/os?filter=name%3DWindows', null],
    ['GET', '/os/count/name=Windows', '/os/count'],
    ['GET', '/os/count', null],
    ['GET', '/os/names/name=Windows', '/os/names'],
    ['GET', '/os/names', null],
    ['GET', '/os/1', null],
    ['GET', '/search?q=win', '/unisearch'],
    ['GET', '/unisearch/win', '/unisearch'],
    ['GET', '/unisearch/win/5', '/unisearch'],
    ['GET', '/unisearch?q=win', null],
];
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $base => $label) {
    foreach ($cases as list($method, $path, $canonical)) {
        $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? '{"name":"n"}' : '';
        $r = apiRouteRun(__FILE__, $method, $base . $path, $body, true, $env);
        $links = aliasSuccessors($r);
        $logged = preg_match_all('/FOG API deprecated .*: alias path /', (string)$r['log']);
        if (null === $canonical) {
            // A canonical path keeps only the unversioned prefix's own Link,
            // to the same path under /api/v1 (tests/api-tls-required).
            $t->check(
                "$label $method $path: canonical, no alias successor Link (got " . implode(',', $links) . ')',
                '/fog' === $base
                    ? 1 === count($links) && 0 === strpos($links[0], '/fog/api/v1' . strtok($path, '?'))
                    : [] === $links
            );
            $t->check("$label $method $path: canonical, no alias log line", 0 === $logged);
            continue;
        }
        $t->check(
            "$label $method $path: one Link successor-version /fog/api/v1$canonical (got " . implode(',', $links) . ", status {$r['status']})",
            ['/fog/api/v1' . $canonical] === $links
        );
        $t->check("$label $method $path: one alias log line", 1 === $logged);
        $t->check(
            "$label $method $path: Deprecation header",
            isset($r['headers']['deprecation'])
        );
    }
}

// The document names each alias on its canonical operation.
FogTestHarness::boot('api-duplicate-paths');
FogTestHarness::fakeDb();
foreach ([true, false] as $v1) {
    $doc = \FOG\Router\OpenAPI::document($v1);
    $label = $v1 ? 'v1' : 'unversioned';
    $p = $doc['paths'];
    $t->check("$label doc: GET /os lists /os/list and /os/all", array_intersect(['/os/list', '/os/all'], (array)($p['/os']['get']['x-fog-deprecated-aliases'] ?? [])) === ['/os/list', '/os/all']);
    $t->check("$label doc: POST /os lists /os/create and /os/new", ['/os/create', '/os/new'] === ($p['/os']['post']['x-fog-deprecated-aliases'] ?? null));
    $t->check("$label doc: DELETE /os/{id} lists /delete and /remove", ['/os/{id}/delete', '/os/{id}/remove'] === ($p['/os/{id}']['delete']['x-fog-deprecated-aliases'] ?? null));
    $t->check("$label doc: /unisearch/{item} is deprecated: true", true === ($p['/unisearch/{item}']['get']['deprecated'] ?? null) && true === ($p['/unisearch/{item}']['post']['deprecated'] ?? null));
    $t->check("$label doc: /unisearch (canonical) is not deprecated", !isset($p['/unisearch']['get']['deprecated']));
    $t->check("$label doc: GET /os is not deprecated", !isset($p['/os']['get']['deprecated']));
}

$t->finish();
