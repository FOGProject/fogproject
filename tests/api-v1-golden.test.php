<?php
/**
 * The /api/v1 data-layer shapes, per class family, against the real Route
 * (ADR 0050 section 9, Phase 3).
 *
 * Every case builds the REAL Route in a php-cgi child (tests/lib/api-route-cgi.php)
 * on the fake database. tests/lib/api-v1-rig.php shapes what the fake answers:
 * a list returns rows, and a single GET returns one row, whose columns carry
 * a date, a zero date, an empty value in a nullable column and a boolean.
 *
 * WHAT IS PINNED:
 *
 *  - The unversioned body of every case is byte-identical to its golden in
 *    tests/fixtures/api-v1-golden/. The goldens were captured with `--capture`
 *    on the tree BEFORE the shaping change, so they prove the unversioned
 *    contract did not move.
 *  - The v1 list body is {data, page, links} and nothing else: no DT_RowId,
 *    no _lang, no recordsTotal. The v1 single body keeps its keys.
 *  - On v1 a timestamp or datetime is RFC 3339 with Z, a zero date and an
 *    empty nullable value are null, and a tinyint(1) is true or false.
 *  - The v1 page links keep the /api/v1 prefix; the Link header is kept.
 *  - With the UTC storage boundary recorded (Asia/Tokyo, east of UTC) a
 *    DATETIME before the boundary is converted from Tokyo, one inside the
 *    window is null, one after it is read as UTC, and a TIMESTAMP is UTC. The
 *    unversioned answer under the same boundary does not move.
 *
 * Usage: php tests/api-v1-golden.test.php
 *        php tests/api-v1-golden.test.php --capture   (rewrites the goldens)
 *        php tests/api-v1-golden.test.php --show <case> [v1]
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

require_once __DIR__ . '/lib/api-v1-rig.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$fixtureDir = __DIR__ . '/fixtures/api-v1-golden';

/**
 * The cases: name => [class, path after the webroot, query].
 *
 * @return array
 */
function v1GoldenCases()
{
    $cases = [];
    foreach (['host', 'image', 'snapin', 'group', 'storagenode', 'task', 'user', 'setting'] as $class) {
        $cases["list-$class"] = [$class, $class, ''];
    }
    // No single storage node: its load probes the node over the network.
    foreach (['host', 'image', 'snapin', 'group', 'task', 'setting'] as $class) {
        $cases["one-$class"] = [$class, "$class/1", ''];
    }
    // The other routes that answer with the list envelope (decision P3-1,
    // widened): search, current (active) and pendingmacs.
    $cases['search-host'] = ['host', 'host/search/lab', ''];
    $cases['active-task'] = ['task', 'task/current', ''];
    $cases['pendingmacs'] = ['macaddressassociation', 'pendingmacs', ''];
    $cases['list-image-paged'] = ['image', 'image', 'length=1'];
    $cases['list-image-fields'] = ['image', 'image', 'fields=name,createdTime,isEnabled'];
    // Scorecard row 13: the routes that are not lists. The rig answers an
    // integer column as text on these (SNAP_V1_TEXTIDS), as PHP 7.4 does.
    $cases['names-host'] = ['host', 'host/names', ''];
    $cases['ids-host'] = ['host', 'host/ids', ''];
    $cases['ids-host-createdTime'] = ['host', 'host/ids/id=1/createdTime', ''];
    $cases['count-host'] = ['host', 'host/count', ''];
    $cases['unisearch'] = ['host', 'unisearch', 'q=a'];
    $cases['savedfilters'] = ['host', 'system/savedfilters', 'table=host'];
    $cases['unisearch-path'] = ['host', 'unisearch/a/1', ''];
    $cases['names-noname'] = ['groupassociation', 'groupassociation/names', ''];

    return $cases;
}

/**
 * The cases of scorecard row 13: not lists, not singles.
 *
 * @return array case names
 */
function v1GoldenValueCases()
{
    return ['names-host', 'ids-host', 'ids-host-createdTime', 'count-host', 'unisearch', 'savedfilters', 'unisearch-path', 'names-noname'];
}

/**
 * Runs one case on one prefix.
 *
 * @param string $name   The case name.
 * @param string $prefix '' or 'api/v1/'.
 * @param array  $env    More child environment.
 *
 * @return array status, type, body, headers, log.
 */
function v1GoldenRun($name, $prefix, array $env = [])
{
    list($class, $path, $query) = v1GoldenCases()[$name];
    $env['SNAP_V1_CLASS'] = $class;
    $env['SNAP_V1_SQL'] = (string)getenv('SNAP_V1_SQL');
    if (false !== strpos($name, '-paged')) {
        $env['SNAP_V1_ROWS'] = '1';
    }
    if (in_array($name, v1GoldenValueCases(), true)) {
        $env['SNAP_V1_TEXTIDS'] = '1';
        $env['SNAP_V1_SAVEDFILTERS'] = '1';
    }
    $r = apiRouteRun(
        __FILE__,
        'GET',
        '/fog/' . $prefix . $path . ('' === $query ? '' : '?' . $query),
        '',
        true,
        $env
    );

    return [
        'status' => $r['status'],
        'type' => $r['type'],
        'body' => $r['body'],
        'headers' => $r['headers'],
        'log' => $r['log'],
    ];
}

if ('--capture' === ($argv[1] ?? '')) {
    @mkdir($fixtureDir, 0775, true);
    foreach (array_keys(v1GoldenCases()) as $name) {
        $a = v1GoldenRun($name, '');
        file_put_contents(
            $fixtureDir . '/' . $name . '.json',
            json_encode(
                ['status' => $a['status'], 'type' => $a['type'], 'body' => $a['body']],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) . "\n"
        );
        echo sprintf("%-20s %d %s\n", $name, $a['status'], $a['type']);
    }
    exit(0);
}

// --show <case> [v1]: prints one answer and the child's error log.
if ('--show' === ($argv[1] ?? '')) {
    $a = v1GoldenRun((string)($argv[2] ?? ''), isset($argv[3]) ? 'api/v1/' : '');
    echo $a['status'] . ' ' . $a['body'] . "\n" . $a['log'] . "\n";
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v1 golden cases did not run');
    $t->skip("no php-cgi binary");
}

$isDate = function ($v) {
    return is_string($v)
        && 1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v);
};
$envelopeKeys = ['draw', 'recordsTotal', 'recordsFiltered', 'truncated', '_searchtypes', '_unadjustednote', '_lang', 'recordsReturned', 'firstUrl', 'prevUrl', 'nextUrl', 'lastUrl'];

foreach (v1GoldenCases() as $name => $case) {
    $goldenFile = $fixtureDir . '/' . $name . '.json';
    $golden = is_readable($goldenFile)
        ? json_decode((string)file_get_contents($goldenFile), true)
        : null;
    $t->check("$name: a golden exists", is_array($golden));
    if (!is_array($golden)) {
        continue;
    }
    $plain = v1GoldenRun($name, '');
    $same = ['status' => $plain['status'], 'type' => $plain['type'], 'body' => $plain['body']] === $golden;
    $t->check("$name: the unversioned answer is byte-identical to its golden", $same);
    if (in_array($name, v1GoldenValueCases(), true)) {
        // The v1 side of these cases is checked in its own block below.
        continue;
    }

    $v1 = v1GoldenRun($name, 'api/v1/');
    $t->check("$name: v1 answers 200 (got {$v1['status']} {$v1['log']})", 200 === $v1['status']);
    $body = json_decode($v1['body'], true);
    $t->check("$name: v1 body is JSON", is_array($body));
    if (!is_array($body)) {
        continue;
    }
    $isList = 0 === strpos($name, 'list-') || 0 === strpos($name, 'search-')
        || 0 === strpos($name, 'active-') || 'pendingmacs' === $name;
    if ($isList) {
        $t->check("$name: v1 list is exactly data, page, links", ['data', 'page', 'links'] === array_keys($body));
        foreach ($envelopeKeys as $gone) {
            $t->check("$name: v1 list has no $gone", !array_key_exists($gone, $body));
        }
        $rows = $body['data'] ?? [];
        $t->check("$name: v1 list has rows", is_array($rows) && count($rows) > 0);
        foreach ((array)$rows as $row) {
            $t->check("$name: v1 row has no DT_RowId", !array_key_exists('DT_RowId', (array)$row));
        }
        $page = (array)($body['page'] ?? []);
        $t->check("$name: page names start, length, returned", ['start', 'length', 'returned'] === array_keys($page));
        $t->check("$name: page.returned is the row count", count((array)$rows) === ($page['returned'] ?? -1));
        $t->check("$name: links names next and prev", ['next', 'prev'] === array_keys((array)($body['links'] ?? [])));
    } else {
        $row = $body;
        $t->check("$name: v1 single keeps its keys (id present)", array_key_exists('id', $row));
        $t->check("$name: v1 single carries no envelope keys", [] === array_intersect($envelopeKeys, array_keys($row)));
    }
    $first = $isList ? (array)(($body['data'] ?? [[]])[0] ?? []) : $body;
    $class = $case[0];
    $want = [
        'host' => ['createdTime' => 'date', 'deployed' => null, 'lastping' => 'date', 'lastcheckin' => null, 'pending' => true, 'enforce' => false, 'imageID' => null],
        'image' => ['createdTime' => 'date', 'deployed' => null, 'isEnabled' => true, 'toReplicate' => false, 'imageEngine' => 'partclone'],
        'snapin' => ['createdTime' => 'date', 'isEnabled' => true, 'shutdown' => false, 'hide' => true, 'packtype' => false, 'returnCodes' => null],
        'group' => ['createdTime' => 'date'],
        'storagenode' => ['isGraphEnabled' => true, 'serveHttps' => false, 'pullHttps' => true, 'graphcolor' => null],
        'task' => ['createdTime' => 'date', 'checkInTime' => null, 'scheduledStartTime' => 'date', 'stateChangedTime' => null, 'wol' => true, 'firmwareFirst' => false],
        'user' => ['createdTime' => 'date', 'api' => true],
        'setting' => [],
        'macaddressassociation' => [],
    ][$class];
    // The widened routes (search, current): values are shaped as on list.
    if ('search-host' === $name) {
        $want = ['createdTime' => 'date', 'deployed' => null];
    }
    if ('active-task' === $name) {
        $want = ['createdTime' => 'date', 'checkInTime' => null, 'scheduledStartTime' => 'date'];
    }
    // A ?fields= row holds only the keys it names.
    if (false !== strpos($name, '-fields')) {
        $want = [];
    }
    foreach ($want as $key => $expect) {
        $got = array_key_exists($key, $first) ? $first[$key] : 'MISSING';
        if ('date' === $expect) {
            $t->check("$name: $key is RFC 3339 with Z (got " . json_encode($got) . ')', $isDate($got));
        } else {
            $t->check("$name: $key is " . json_encode($expect) . ' (got ' . json_encode($got) . ')', $expect === $got);
        }
    }
}

// Exact values, so a shift of the zone is caught and not only the shape.
$one = json_decode(v1GoldenRun('one-image', 'api/v1/')['body'], true);
$t->check('image createdTime is the stored 09:15:30 read as UTC', '2026-11-01T09:15:30Z' === ($one['createdTime'] ?? ''));
$t->check('image deployed (empty, nullable) is null', array_key_exists('deployed', $one) && null === $one['deployed']);
$list = json_decode(v1GoldenRun('list-host', 'api/v1/')['body'], true);
$t->check('host list createdTime is the stored value read as UTC', '2026-12-12T14:03:00Z' === ($list['data'][0]['createdTime'] ?? ''));
$t->check('host list deployed (zero date) is null', array_key_exists('deployed', $list['data'][0]) && null === $list['data'][0]['deployed']);
$t->check('host list lastping is the stored value read as UTC', '2026-12-10T08:00:00Z' === ($list['data'][0]['lastping'] ?? ''));
$group = json_decode(v1GoldenRun('one-group', 'api/v1/')['body'], true);
$t->check('group single autoSpeedSplit "1" is true', true === ($group['autoSpeedSplit'] ?? null));

// Paging: the links are v1 URLs and the page block says where the page is.
$paged = json_decode(v1GoldenRun('list-image-paged', 'api/v1/')['body'], true);
$t->check('paged: page.length is 1', 1 === ($paged['page']['length'] ?? null));
$t->check('paged: page.start is 0', 0 === ($paged['page']['start'] ?? null));
$t->check('paged: page.returned is 1', 1 === ($paged['page']['returned'] ?? null));
$next = (string)($paged['links']['next'] ?? '');
$t->check("paged: links.next keeps the v1 prefix (got '$next')", 0 === strpos($next, '/fog/api/v1/image?'));
$t->check('paged: links.next asks for the second row', false !== strpos($next, 'start=1'));
$t->check('paged: links.prev is null on the first page', array_key_exists('prev', $paged['links']) && null === $paged['links']['prev']);
$pagedPlain = json_decode(v1GoldenRun('list-image-paged', '')['body'], true);
$t->check('paged: unversioned nextUrl has no v1 prefix', 0 === strpos((string)($pagedPlain['nextUrl'] ?? ''), '/fog/image?'));
$linkHeader = v1GoldenRun('list-image-paged', 'api/v1/')['headers']['link'] ?? '';
$t->check("paged: the Link header is kept on v1 (got '$linkHeader')", false !== strpos($linkHeader, '/fog/api/v1/image?') && false !== strpos($linkHeader, 'rel="next"'));

// Cursor paging: no offset, the links carry the cursor.
$cursorCase = apiRouteRun(
    __FILE__,
    'GET',
    '/fog/api/v1/image?cursor=&length=1',
    '',
    true,
    ['SNAP_V1_CLASS' => 'image', 'SNAP_V1_ROWS' => '2']
);
$cursor = json_decode($cursorCase['body'], true);
$t->check('cursor: answers 200 (got ' . $cursorCase['status'] . ' ' . substr($cursorCase['body'], 0, 200) . ')', 200 === $cursorCase['status']);
$t->check('cursor: the body is data, page, links', is_array($cursor) && ['data', 'page', 'links'] === array_keys($cursor));
$t->check('cursor: page.start is null', is_array($cursor) && array_key_exists('start', $cursor['page']) && null === $cursor['page']['start']);
$t->check('cursor: page.length is 1', 1 === ($cursor['page']['length'] ?? null));
$t->check('cursor: links.next carries the cursor and the v1 prefix', false !== strpos((string)($cursor['links']['next'] ?? ''), '/fog/api/v1/image?') && false !== strpos((string)($cursor['links']['next'] ?? ''), 'cursor='));
$t->check('cursor: no nextCursor key in the body', is_array($cursor) && !array_key_exists('nextCursor', $cursor));

// ?fields= still trims, and v1 shapes what is left.
$fields = json_decode(v1GoldenRun('list-image-fields', 'api/v1/')['body'], true);
$t->check('fields: a row has id, name, createdTime, isEnabled only', [] === array_diff(array_keys((array)($fields['data'][0] ?? [])), ['id', 'name', 'createdTime', 'isEnabled']) && isset($fields['data'][0]['createdTime']));
$t->check('fields: isEnabled is true', true === ($fields['data'][0]['isEnabled'] ?? null));

// The UTC storage boundary, east of UTC. Boundary 2026-12-01 00:00:00 UTC,
// prior zone Asia/Tokyo (+09:00): the window is 9 hours.
$tokyo = ['SNAP_EPOCH' => 'Asia/Tokyo|2026-12-01 00:00:00'];
$ctxCases = [
    // DATETIME columns (host.deployed is datetime; the list serves the value).
    'before the boundary: read in Tokyo' => ['2026-11-30 12:00:00', '2026-11-30T03:00:00Z'],
    'inside the window: unknown, null' => ['2026-12-01 05:00:00', null],
    'at the end of the window: UTC' => ['2026-12-01 09:00:00', '2026-12-01T09:00:00Z'],
    'long after: UTC' => ['2026-12-12 14:03:00', '2026-12-12T14:03:00Z'],
];
foreach ($ctxCases as $label => $pair) {
    $env = $tokyo + ['SNAP_V1_CLASS' => 'host', 'SNAP_V1_DEPLOYED' => $pair[0]];
    $r = apiRouteRun(__FILE__, 'GET', '/fog/api/v1/host/1', '', true, $env);
    $b = json_decode($r['body'], true);
    $got = is_array($b) && array_key_exists('deployed', $b) ? $b['deployed'] : 'MISSING';
    $t->check("epoch Tokyo, datetime $label (got " . json_encode($got) . ')', $pair[1] === $got);
    // The same request on the unversioned route is not reshaped.
    $u = apiRouteRun(__FILE__, 'GET', '/fog/host/1', '', true, $env);
    $ub = json_decode($u['body'], true);
    $t->check('epoch Tokyo, unversioned deployed is the stored text ' . json_encode($pair[0]), is_array($ub) && $pair[0] === ($ub['deployed'] ?? null));
}
// The TIMESTAMP column is UTC whatever the value: the stored default, then
// one before the boundary and one inside the DATETIME window (not null).
$tsEnv = $tokyo + ['SNAP_V1_CLASS' => 'host'];
$r = apiRouteRun(__FILE__, 'GET', '/fog/api/v1/host/1', '', true, $tsEnv);
$b = json_decode($r['body'], true);
$ts = is_array($b) ? ($b['createdTime'] ?? 'MISSING') : 'MISSING';
$t->check('epoch Tokyo, timestamp createdTime is UTC (got ' . json_encode($ts) . ')', '2026-12-12T14:03:00Z' === $ts);
foreach (['2026-11-30 12:00:00' => '2026-11-30T12:00:00Z', '2026-12-01 05:00:00' => '2026-12-01T05:00:00Z'] as $stored => $wire) {
    $r = apiRouteRun(__FILE__, 'GET', '/fog/api/v1/host/1', '', true, $tsEnv + ['SNAP_V1_CREATED' => $stored]);
    $b = json_decode($r['body'], true);
    $t->check("epoch Tokyo, timestamp $stored is never pre-boundary or null (got " . json_encode($b['createdTime'] ?? 'MISSING') . ')', $wire === ($b['createdTime'] ?? 'MISSING'));
}

// Scorecard row 13: names, ids, count, unisearch and system/savedfilters type
// their stored values on v1 and keep their keys and envelopes. The rig answers
// every integer column as text (SNAP_V1_TEXTIDS), as PHP 7.4 does.
$valueEnv = ['SNAP_V1_CLASS' => 'host', 'SNAP_V1_TEXTIDS' => '1', 'SNAP_V1_SAVEDFILTERS' => '1'];
$dual = function ($method, $path, $body = '', array $env = []) use ($valueEnv) {
    $env += $valueEnv;
    $out = [];
    foreach (['' => 'plain', 'api/v1/' => 'v1'] as $prefix => $label) {
        $r = apiRouteRun(__FILE__, $method, '/fog/' . $prefix . $path, $body, true, $env);
        $out[$label] = $r + ['json' => json_decode($r['body'], true)];
    }

    return $out;
};

$names = $dual('GET', 'host/names');
$t->check('names: v1 answers 200', 200 === $names['v1']['status']);
$t->check('names: the unversioned id is text on this rig', is_string($names['plain']['json']['data'][0]['id'] ?? null));
$t->check('names: v1 body is data and nothing else', ['data'] === array_keys((array)$names['v1']['json']));
$rows = (array)($names['v1']['json']['data'] ?? []);
$t->check('names: v1 has the same rows as the unversioned answer', count($rows) === count((array)$names['plain']['json']['data']) && count($rows) > 0);
foreach ($rows as $i => $row) {
    $t->check("names: v1 row $i keeps id and name only", ['id', 'name'] === array_keys($row));
    $t->check("names: v1 row $i id is an int", is_int($row['id'] ?? null));
    $t->check("names: v1 row $i name is the stored string", ($names['plain']['json']['data'][$i]['name'] ?? null) === ($row['name'] ?? ''));
}

// A class with no name column: the body does not move on either prefix.
$noname = $dual('GET', 'groupassociation/names', '', ['SNAP_V1_CLASS' => 'groupassociation']);
$t->check('names, no name column: v1 body is {"data":[]}', '{"data":[]}' === $noname['v1']['body'] && $noname['plain']['body'] === $noname['v1']['body']);

$ids = $dual('GET', 'host/ids');
$t->check('ids: v1 answers 200', 200 === $ids['v1']['status']);
$t->check('ids: v1 body is data and nothing else', ['data'] === array_keys((array)$ids['v1']['json']));
$vals = (array)($ids['v1']['json']['data'] ?? []);
$t->check('ids: v1 has rows', count($vals) > 0);
$t->check('ids: every v1 id is an int', [] === array_filter($vals, function ($v) { return !is_int($v); }));
$idsDate = $dual('GET', 'host/ids/id=1/createdTime');
$dates = (array)($idsDate['v1']['json']['data'] ?? []);
$t->check('ids createdTime: v1 has rows', count($dates) > 0);
$t->check('ids createdTime: every value is RFC 3339 with Z', [] === array_filter($dates, function ($v) use ($isDate) { return !$isDate($v); }));
$t->check('ids createdTime: the unversioned values stay the stored text', '2026-12-12 14:03:00' === ($idsDate['plain']['json']['data'][0] ?? null));
// A refused ids request answers a problem, not data. The refusal exits
// before the arm, so this does not pin the >= 400 guard in _v1Shape().
$bad = $dual('GET', 'host/ids/id=1/nosuchfield');
$t->check('ids, unknown field: v1 answers 400 and no data key', 400 === $bad['v1']['status'] && !array_key_exists('data', (array)$bad['v1']['json']));

$count = $dual('GET', 'host/count');
$t->check('count: v1 body is total and nothing else', ['total'] === array_keys((array)$count['v1']['json']));
$t->check('count: v1 total is an int', is_int($count['v1']['json']['total'] ?? null));
$t->check('count: the unversioned total is an int too', is_int($count['plain']['json']['total'] ?? null));
$t->check('count: v1 and unversioned bodies are byte-identical', $count['plain']['body'] === $count['v1']['body']);

// unisearch: GET query, GET path, POST path and POST form.
$searches = [
    'GET q' => $dual('GET', 'unisearch?q=a'),
    'GET path' => $dual('GET', 'unisearch/a/1'),
    'POST path' => $dual('POST', 'unisearch/a/1'),
    'POST form' => $dual('POST', 'unisearch', 'q=a&limit=1'),
];
foreach ($searches as $label => $pair) {
    $t->check("unisearch $label: v1 answers 200 (got {$pair['v1']['status']})", 200 === $pair['v1']['status']);
    $p = (array)$pair['plain']['json'];
    $v = (array)$pair['v1']['json'];
    $t->check("unisearch $label: v1 has the unversioned keys in the unversioned order", array_keys($p) === array_keys($v));
    $t->check("unisearch $label: _query and _lang are unchanged", ($p['_query'] ?? 1) === ($v['_query'] ?? 2) && ($p['_lang'] ?? 1) === ($v['_lang'] ?? 2));
    $t->check("unisearch $label: _results is unchanged and ints", ($p['_results'] ?? 1) === ($v['_results'] ?? 2));
    $buckets = array_diff(array_keys($v), ['_query', '_lang', '_results']);
    $t->check("unisearch $label: there are buckets", count($buckets) > 5);
    foreach ($buckets as $bucket) {
        foreach ((array)$v[$bucket] as $i => $row) {
            $t->check("unisearch $label: $bucket row $i has id and name only", ['id', 'name'] === array_keys((array)$row));
            $t->check("unisearch $label: $bucket row $i id is an int", is_int($row['id'] ?? null));
        }
    }
}
// The ipxe bucket is typed by pxeMenu, the table it queried (not ipxeTable).
$ipxe = (array)($searches['GET q']['v1']['json']['ipxe'] ?? []);
$t->check('unisearch ipxe: the bucket has rows', count($ipxe) > 0);
$t->check('unisearch ipxe: the id is an int, typed by pxeMenu', is_int($ipxe[0]['id'] ?? null));
$t->check('unisearch ipxe: the unversioned id is text', is_string($searches['GET q']['plain']['json']['ipxe'][0]['id'] ?? null));

// system/savedfilters: only `modified` changes.
$sf = $dual('GET', 'system/savedfilters?table=host');
$t->check('savedfilters: v1 answers 200', 200 === $sf['v1']['status']);
$t->check('savedfilters: v1 has the unversioned keys', array_keys((array)$sf['plain']['json']) === array_keys((array)$sf['v1']['json']));
$f1 = (array)($sf['v1']['json']['filters'] ?? []);
$f0 = (array)($sf['plain']['json']['filters'] ?? []);
$t->check('savedfilters: modified is RFC 3339 with Z (got ' . json_encode($f1[0]['modified'] ?? 'MISSING') . ')', '2026-12-10T09:30:00Z' === ($f1[0]['modified'] ?? ''));
$t->check('savedfilters: an empty modified is null', array_key_exists('modified', (array)($f1[1] ?? [])) && null === $f1[1]['modified']);
$t->check('savedfilters: the unversioned modified is the stored text and ""', '2026-12-10 09:30:00' === ($f0[0]['modified'] ?? '') && '' === ($f0[1]['modified'] ?? 'MISSING'));
$t->check('savedfilters: sharedBy stays the empty string', '' === ($f1[0]['sharedBy'] ?? 'MISSING'));
$t->check('savedfilters: nothing else changed', array_diff_key((array)$f0[0], ['modified' => 1]) === array_diff_key((array)$f1[0], ['modified' => 1]));

// The UTC storage boundary east of UTC, on the DATETIME `modified`.
foreach ([
    'before the boundary: read in Tokyo' => ['2026-11-30 12:00:00', '2026-11-30T03:00:00Z'],
    'inside the window: unknown, null' => ['2026-12-01 05:00:00', null],
    'after the window: UTC' => ['2026-12-01 09:00:00', '2026-12-01T09:00:00Z'],
] as $label => $pair) {
    $r = apiRouteRun(
        __FILE__,
        'GET',
        '/fog/api/v1/system/savedfilters?table=host',
        '',
        true,
        $valueEnv + $tokyo + ['SNAP_V1_SFMODIFIED' => $pair[0]]
    );
    $b = json_decode($r['body'], true);
    $got = is_array($b) && isset($b['filters'][0]) ? $b['filters'][0]['modified'] : 'MISSING';
    $t->check("epoch Tokyo, saved filter modified $label (got " . json_encode($got) . ')', $pair[1] === $got);
}

// An arm of names()/ids() inside another read must not replace that read's
// own arm. A host GET reads its MACs through getIds(); its booleans stay shaped.
$single = apiRouteRun(__FILE__, 'GET', '/fog/api/v1/host/1', '', true, ['SNAP_V1_CLASS' => 'host', 'SNAP_V1_SQL' => '1']);
$sb = json_decode($single['body'], true);
$t->check('arm isolation: the host GET really reads its MACs through ids()', false !== strpos($single['log'], 'SELECT `hmMAC` FROM `hostMAC`'));
$t->check('arm isolation: the host GET is still shaped (pending is true)', is_array($sb) && true === ($sb['pending'] ?? null));

$t->finish();
