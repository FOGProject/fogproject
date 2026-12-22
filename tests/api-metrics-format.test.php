<?php
/**
 * The metrics text is valid, and no label can hold what it must not (ADR 0067).
 *
 * - Every family renders in both formats, and a parser written from the
 *   format specifications (tests/lib/prometheus-parser.php) reads back the
 *   values that went in.
 * - The Accept header picks the format as ADR 0067 D1 says.
 * - The list of families is the one of D5, and every label is on the allow
 *   list of THIS file. An unknown metric, or a label such as host or ip, makes
 *   the renderer throw.
 * - Initiator::sanitizeOutput() leaves the two content types alone. The real
 *   buffer is checked in tests/api-metrics-auth-db.test.php.
 *
 * DB-free.
 *
 * Usage: php tests/api-metrics-format.test.php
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

use FOG\Auth\Authorization;
use FOG\Router\Metrics;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/prometheus-parser.php';

FogTestHarness::boot('api-metrics-format');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * The error a call throws, or ''.
 *
 * @param callable $call  The call.
 * @param string   $class The class it must be.
 *
 * @return string
 */
function metricsThrown(callable $call, $class)
{
    try {
        $call();
    } catch (\Throwable $e) {
        return $e instanceof $class ? $e->getMessage() : 'other: ' . get_class($e);
    }

    return '';
}

// ---- the list (D5). Written out here, so a new metric or a new label is an
// edit of this file that somebody reviews.
$d5 = [
    'fog_build_info' => ['gauge', ['version', 'schema', 'schema_steps', 'php_version']],
    'fog_tasks_active' => ['gauge', ['state', 'type']],
    'fog_multicast_sessions_active' => ['gauge', []],
    'fog_storage_nodes' => ['gauge', ['state']],
    'fog_storage_group_free_bytes' => ['gauge', ['storage_group_id']],
    'fog_agents_checked_in' => ['gauge', ['window_minutes']],
    'fog_webhook_deliveries' => ['gauge', ['state']],
    'fog_webhook_endpoints_paused' => ['gauge', []],
    'fog_api_rate_limited_requests' => ['gauge', []],
    'fog_api_failed_sign_ins' => ['gauge', []],
    'fog_http_metrics_available' => ['gauge', []],
    'fog_http_requests_total' => ['counter', ['route', 'method', 'status_class']],
    'fog_http_request_duration_seconds' => ['histogram', ['route', 'method', 'status_class', 'le']],
    'fog_scrape_family_success' => ['gauge', ['family']],
];
$list = [];
// Read at run time: this compares the list as it is shipped.
foreach ((new \ReflectionClassConstant(Metrics::class, 'FAMILIES'))->getValue() as $family => $about) {
    $list[$family] = [$about['type'], $about['labels']];
}
$t->check('the families, types and labels are those of ADR 0067 D5', $d5 === $list);
// Every value set of these is bounded: a fixed word, a version, a route
// name or the ID of a storage group.
$allowed = [
    'version', 'schema', 'schema_steps', 'php_version', 'state', 'type',
    'storage_group_id', 'window_minutes', 'route', 'method', 'status_class', 'le', 'family'
];
foreach (Metrics::FAMILIES as $family => $about) {
    $extra = array_diff($about['labels'], $allowed);
    $t->check("$family carries only allowed labels (" . implode(', ', $extra) . ')', [] === $extra);
}

// ---- refusals.
foreach (['host', 'hostname', 'mac', 'ip', 'user', 'token', 'path', 'url', 'name'] as $label) {
    foreach (['fog_tasks_active', 'fog_http_requests_total'] as $family) {
        $t->check(
            "$family with the label $label is refused",
            false !== strpos(
                metricsThrown(static function () use ($family, $label) {
                    Metrics::render([$family => [[[$label => 'x'], 1]]]);
                }, \LogicException::class),
                'Label not allowed'
            )
        );
    }
}
$t->check(
    'a metric that is not in the list is refused',
    false !== strpos(
        metricsThrown(static function () {
            Metrics::render(['fog_hosts' => [[[], 1]]]);
        }, \LogicException::class),
        'Unknown metric'
    )
);

// ---- every family, both formats, through the parser.
$http = ['route' => 'list', 'method' => 'GET', 'status_class' => '2xx'];
$samples = [
    'fog_scrape_family_success' => [[['family' => 'fog_build_info'], 1], [['family' => 'fog_tasks_active'], 0]],
    'fog_build_info' => [[['version' => "1.9  \"q\" \\ \n end", 'schema' => 570, 'schema_steps' => 3, 'php_version' => '8.3'], 1]],
    'fog_tasks_active' => [[['state' => 'queued', 'type' => 'deploy'], 4], [['state' => 'queued', 'type' => 'capture'], 0]],
    'fog_multicast_sessions_active' => [[[], 2]],
    'fog_storage_nodes' => [[['state' => 'up'], 1], [['state' => 'down'], 0], [['state' => 'disabled'], 0]],
    'fog_storage_group_free_bytes' => [[['storage_group_id' => 1], 9223372036854775807]],
    'fog_agents_checked_in' => [[['window_minutes' => 5], 1], [['window_minutes' => 60], 2]],
    'fog_webhook_deliveries' => [[['state' => 'pending'], 1], [['state' => 'dead'], 0]],
    'fog_webhook_endpoints_paused' => [[[], 0]],
    'fog_api_rate_limited_requests' => [[[], 0]],
    'fog_api_failed_sign_ins' => [[[], 0]],
    'fog_http_metrics_available' => [[[], 1]],
    'fog_http_requests_total' => [[$http, 12], [['status_class' => '4xx'] + $http, 1]],
    'fog_http_request_duration_seconds' => [
        [$http, ['buckets' => [[0.005, 1], [0.25, 7], [1, 12], [10, 12]], 'sum' => 3.25, 'count' => 12]]
    ],
];
$t->check('the samples cover every family', [] === array_diff_key(Metrics::FAMILIES, $samples));
foreach (['0.0.4' => false, 'OpenMetrics' => true] as $format => $open) {
    $text = Metrics::render($samples, $open);
    $parsed = [];
    $error = metricsThrown(static function () use ($text, $open, &$parsed) {
        $parsed = prometheusParse($text, $open);
    }, \RuntimeException::class);
    $t->check("$format: the parser accepts it ($error)", '' === $error);
    if ('' !== $error) {
        continue;
    }
    $counter = $open ? 'fog_http_requests' : 'fog_http_requests_total';
    $names = str_replace('fog_http_requests_total', $counter, array_keys(Metrics::FAMILIES));
    $t->check("$format: one block for each family, in the order of the list", $names === array_keys($parsed));
    foreach (Metrics::FAMILIES as $family => $about) {
        $name = 'fog_http_requests_total' === $family ? $counter : $family;
        $t->check(
            "$format: $family has its type and its help",
            $about['type'] === $parsed[$name]['type'] && $about['help'] === $parsed[$name]['help']
        );
        if ('histogram' === $about['type']) {
            continue;
        }
        $want = [];
        foreach ($samples[$family] as list($labels, $value)) {
            $want[] = ['name' => $family, 'labels' => array_map('strval', $labels), 'value' => (float)$value];
        }
        $t->check("$format: $family reads back as it went in", $want === $parsed[$name]['samples']);
    }
    $buckets = [];
    foreach ($parsed['fog_http_request_duration_seconds']['samples'] as $s) {
        $buckets[] = substr($s['name'], 33) . ' ' . ($s['labels']['le'] ?? '') . ' ' . $s['value'];
    }
    $t->check(
        "$format: the histogram has its buckets, +Inf, the sum and the count (" . implode('; ', $buckets) . ')',
        ['_bucket 0.005 1', '_bucket 0.25 7', '_bucket 1.0 12', '_bucket 10.0 12', '_bucket +Inf 12', '_sum  3.25', '_count  12'] === $buckets
    );
}
$t->check('0.0.4 has no # EOF', false === strpos(Metrics::render($samples), '# EOF'));
$t->check('a family with no samples given is absent', '' === Metrics::render([]) && "# EOF\n" === Metrics::render([], true));

// A locale with a decimal comma does not change a number.
$before = Metrics::render($samples);
$locale = setlocale(LC_ALL, '0');
if (false !== setlocale(LC_ALL, ['de_DE.UTF-8', 'de_DE.utf8', 'de_DE', 'fr_FR.UTF-8'])) {
    $comma = localeconv()['decimal_point'];
    $after = Metrics::render($samples);
    // With mixed categories the string is LC_CTYPE=...;LC_NUMERIC=..., which
    // setlocale() takes back as it is.
    setlocale(LC_ALL, (string)$locale);
    $t->check('the locale is put back', $locale === setlocale(LC_ALL, '0'));
    $t->check("a locale with the decimal point '$comma' changes nothing", ',' === $comma && $before === $after);
} else {
    echo "note: no locale with a decimal comma is installed; that check did not run\n";
}

// ---- the parser itself refuses what the formats forbid. Without this, a
// parser that accepts everything would make the checks above mean nothing.
$g = "# HELP a h\n# TYPE a gauge\n";
$h = "# HELP a h\n# TYPE a histogram\n";
// Each row names a part of the message, so a fault in the parser itself does
// not count as a refusal.
$bad = [
    'no line feed at the end' => [$g . 'a 1', false, 'does not end with a line feed'],
    'a second TYPE' => [$g . "# TYPE a gauge\na 1\n", false, 'a second TYPE'],
    'a duplicate series' => [$g . "a{x=\"1\",y=\"2\"} 1\na{y=\"2\",x=\"1\"} 1\n", false, 'a duplicate series'],
    'a family in two blocks' => [
        $g . "a 1\n# HELP b h\n# TYPE b gauge\nb 1\n# HELP a h\na 2\n", false, 'not in one block'
    ],
    'a bad metric name' => ["# HELP a-b h\n# TYPE a-b gauge\na-b 1\n", false, 'not HELP or TYPE'],
    'a bad label name' => [$g . "a{1x=\"1\"} 1\n", false, 'a malformed label set'],
    'a raw quote in a label' => [$g . "a{x=\"1\"2\"} 1\n", false, 'a malformed label set'],
    'an unknown escape' => [$g . "a{x=\"\\t\"} 1\n", false, 'an escape that is not in the format'],
    'a decimal comma' => [$g . "a 1,5\n", false, 'the value is not a number'],
    'a bucket that falls' => [
        $h . "a_bucket{le=\"1.0\"} 5\na_bucket{le=\"+Inf\"} 4\na_sum 1\na_count 4\n", false, 'a bucket falls'
    ],
    'a +Inf bucket that is not the count' => [
        $h . "a_bucket{le=\"+Inf\"} 4\na_sum 1\na_count 5\n", false, 'the +Inf bucket is not the count'
    ],
    'no +Inf bucket' => [
        $h . "a_bucket{le=\"1.0\"} 4\na_sum 1\na_count 4\n", false, 'the +Inf bucket is not the count'
    ],
    'no # EOF in OpenMetrics' => [$g . "a 1\n", true, 'does not end with # EOF'],
    'text after # EOF' => [$g . "# EOF\na 1\n", true, 'does not end with # EOF'],
    'an OpenMetrics counter family named _total' => [
        "# HELP a_total h\n# TYPE a_total counter\na_total 1\n# EOF\n", true, 'counter family named _total'
    ],
    'an OpenMetrics counter sample without _total' => [
        "# HELP a h\n# TYPE a counter\na 1\n# EOF\n", true, 'not of the family a'
    ],
    'an OpenMetrics comma after the last label' => [
        $g . "a{x=\"1\",} 1\n# EOF\n", true, 'a comma after the last label'
    ],
];
foreach ($bad as $what => list($text, $open, $message)) {
    $got = metricsThrown(static function () use ($text, $open) {
        prometheusParse($text, $open);
    }, \RuntimeException::class);
    $t->check("the parser refuses $what ($got)", false !== strpos($got, $message));
}
// 0.0.4 allows that comma.
$t->check(
    'the parser takes a comma after the last label in 0.0.4',
    ['x' => '1'] === prometheusParse($g . "a{x=\"1\",} 1\n", false)['a']['samples'][0]['labels']
);

// ---- the Accept header (D1).
$om = 'application/openmetrics-text';
foreach (
    [
        [null, false], ['', false], ['*/*', false], ['text/plain', false],
        ['application/json', false], ['text/html, */*;q=0.1', false],
        [$om, true], [$om . '; version=1.0.0; charset=utf-8', true],
        [$om . ';version="1.0.0"', true], ['Application/OpenMetrics-Text', true],
        [$om . ';q=0.5, text/plain;q=0.5', false],
        [$om . ';q=0.5, text/plain;q=0.4', true],
        [$om . ';q=0.4, text/plain;q=0.5', false],
        [$om . ';q=0.5, */*;q=0.9', false],
        [$om . ';q=0', false], [$om . ';q=bad', false],
        // The version FOG does not send.
        [$om . ';version=0.0.1', false],
        // What Prometheus 2 and 3 send.
        [$om . ';version=1.0.0;q=0.5,' . $om . ';version=0.0.1;q=0.4,text/plain;version=0.0.4;q=0.3,*/*;q=0.2', true],
        [$om . ';version=1.0.0;escaping=allow-utf-8;q=0.6,' . $om . ';version=0.0.1;q=0.5,text/plain;version=1.0.0;escaping=allow-utf-8;q=0.4,text/plain;version=0.0.4;q=0.3,*/*;q=0.2', true],
        ['text/plain;version=0.0.4;q=0.6,' . $om . ';version=1.0.0;q=0.5', false],
    ] as list($accept, $want)
) {
    $t->check(
        'Accept ' . var_export($accept, true) . ' answers ' . ($want ? 'OpenMetrics' : '0.0.4'),
        $want === Metrics::wantsOpenMetrics($accept)
    );
}

// ---- the permission (D3, D4).
$t->check('the route needs system.metrics.view', 'system.metrics.view' === Authorization::resolveApiPermission('metrics'));
$t->check('the scope the handler asks for is the same name', Metrics::SCOPE === Authorization::resolveApiPermission('metrics'));
$t->check(
    'a role can hold it: the system node declares metrics.view',
    in_array('metrics.view', Authorization::coreRegistry()['system'], true)
);
$t->check(
    'its label says that it reads all sites',
    false !== strpos(Authorization::permActionLabels()['metrics.view'] ?? '', 'all sites')
);
$t->check(
    'a role that holds system.* covers it, and one that holds system.export does not',
    Authorization::covers(['system.*'], 'system.metrics.view')
    && !Authorization::covers(['system.export', 'system.view', 'system.metrics'], 'system.metrics.view')
);
$seeded = [];
$commons = dirname(__DIR__) . '/packages/web/commons';
foreach (array_merge([$commons . '/schema.php', $commons . '/schema-named.php'], (array)glob($commons . '/schema-named/*.php')) as $file) {
    if (false !== strpos((string)file_get_contents($file), 'metrics.view')) {
        $seeded[] = basename($file);
    }
}
$t->check('no schema step seeds it into a role (' . implode(', ', $seeded) . ')', [] === $seeded);

$t->finish();
