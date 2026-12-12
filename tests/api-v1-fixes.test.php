<?php
/**
 * The /api/v1 data layer, second round (ADR 0050 section 9).
 *
 * Every case builds the REAL Route in a php-cgi child on the fake database
 * (tests/lib/api-route-cgi.php, tests/lib/api-v1-rig.php).
 *
 * WHAT IS PINNED:
 *
 *  - A bulk edit (PUT <class>/join) applies ONE decoded body to every named
 *    object, and the task join applies it twice (a dry run, then the save).
 *    The v1 conversion of a datetime runs on a copy of the body, so every
 *    object stores the value converted once. Two ids and a zoned datetime on
 *    host/join, and one id on task/join, both succeed.
 *  - A v1 plain or IN filter on a datetime column needs a zone and is
 *    converted to the storage zone, as an operator operand is. A naive value
 *    is 422 validation.invalid naming the field. The unversioned filter is
 *    unchanged.
 *  - A GET then PUT round trip of a server-owned datetime is unchanged on v1
 *    even for a value written in the prior zone before the epoch (Tokyo,
 *    before the boundary). A different instant is still 422.
 *  - An active epoch with no usable boundary or prior zone shows every
 *    DATETIME as null on v1 and keeps the TIMESTAMP rule.
 *
 * Usage: php tests/api-v1-fixes.test.php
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

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v1 fix cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$run = function ($method, $uri, $body = '', array $more = []) {
    return apiRouteRun(
        __FILE__,
        $method,
        $uri,
        '' === $body ? '' : json_encode($body),
        true,
        $more + ['SNAP_V1_WRITES' => '1', 'SNAP_V1_BINDS' => '1']
    );
};
// The bound values of every INSERT and UPDATE, from the child's log.
$writes = function ($r) {
    preg_match_all('/WRITE (\{.*\})/', $r['log'], $m);

    return array_map(function ($w) {
        return (array)json_decode($w, true);
    }, $m[1]);
};
// Every value one named parameter took in the writes.
$written = function ($r, $param) use ($writes) {
    $out = [];
    foreach ($writes($r) as $w) {
        if (array_key_exists($param, $w)) {
            $out[] = $w[$param];
        }
    }

    return $out;
};
$binds = function ($r) {
    preg_match_all('/BIND ("(?:[^"\\\\]|\\\\.)*")/', $r['log'], $m);

    return array_map('json_decode', $m[1]);
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};

// ------------------------------------------------------------- bulk edit

$r = $run('PUT', '/fog/api/v1/host/join', ['ids' => [1, 2], 'deployed' => '2026-12-12T08:03:00-06:00'], ['SNAP_V1_CLASS' => 'host']);
$stored = $written($r, ':hostLastDeploy_set');
$t->check("bulk host edit with a zone is 202, not 422 (got {$r['status']})", 202 === $r['status']);
$t->check('bulk host edit writes both objects (got ' . count($stored) . ')', 2 === count($stored));
$t->check('bulk host edit stores each value converted once', $stored === ['2026-12-12 14:03:00', '2026-12-12 14:03:00']);

$r = $run('PUT', '/fog/api/v1/task/join', ['ids' => [1], 'scheduledStartTime' => '2026-12-12T14:03:00Z'], ['SNAP_V1_CLASS' => 'task', 'SNAP_V1_TASKTYPES' => '1']);
$stored = $written($r, ':taskScheduledStartTime_set');
$t->check("bulk task edit with Z is 202 (got {$r['status']} " . substr($r['body'], 0, 120) . ')', 202 === $r['status']);
$t->check('bulk task edit stores the value converted once, in the dry run and the save', [] !== $stored && ['2026-12-12 14:03:00'] === array_values(array_unique($stored)));
$r = $run('PUT', '/fog/api/v1/task/join', ['ids' => [1], 'scheduledStartTime' => '2026-12-12T08:03:00-06:00'], ['SNAP_V1_CLASS' => 'task', 'SNAP_V1_TASKTYPES' => '1']);
$stored = $written($r, ':taskScheduledStartTime_set');
$t->check('bulk task edit with an offset is converted once', 202 === $r['status'] && [] !== $stored && ['2026-12-12 14:03:00'] === array_values(array_unique($stored)));
$r = $run('PUT', '/fog/api/v1/task/join', ['ids' => [1], 'scheduledStartTime' => '2026-12-12 14:03:00'], ['SNAP_V1_CLASS' => 'task', 'SNAP_V1_TASKTYPES' => '1']);
$t->check("bulk task edit with a naive value is 422 (got {$r['status']})", 422 === $r['status'] && 'validation.invalid' === $code($r));

// ----------------------------------------------------- plain and IN filters

$img = ['SNAP_V1_CLASS' => 'image', 'SNAP_V1_SQL' => '1'];
$r = $run('GET', '/fog/api/v1/image?filter=' . rawurlencode('createdTime=2026-12-11T18:00:00-06:00'), '', $img);
$t->check("v1 plain filter with a zone is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('v1 plain filter is compared in the storage zone', false !== strpos($r['log'], "`imageDateTime` = '2026-12-12 00:00:00'"));
$r = $run('GET', '/fog/api/v1/image?filter=' . rawurlencode('createdTime=2026-12-12T09:00:00+09:00'), '', $img);
$t->check('v1 plain filter keeps the `+` of a zone (not a LIKE)', 200 === $r['status'] && false === strpos($r['log'], '`imageDateTime` LIKE'));
$t->check('... and converts it', false !== strpos($r['log'], "`imageDateTime` = '2026-12-12 00:00:00'"));
$r = $run('GET', '/fog/api/v1/image?filter=' . rawurlencode('createdTime=2026-12-12T00:00:00Z,2026-12-13T00:00:00Z'), '', $img);
$t->check("v1 IN filter with zones is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('v1 IN filter converts each value', false !== strpos($r['log'], "'2026-12-12 00:00:00'") && false !== strpos($r['log'], "'2026-12-13 00:00:00'") && false !== strpos($r['log'], '`imageDateTime` IN'));
foreach (['2026-12-12 00:00:00', '2026-12-12T00:00:00', '2026-12-12', 'x'] as $bad) {
    $r = $run('GET', '/fog/api/v1/image?filter=' . rawurlencode('createdTime=' . $bad), '', $img);
    $t->check('v1 plain filter ' . json_encode($bad) . " is 422 (got {$r['status']})", 422 === $r['status'] && 'validation.invalid' === $code($r) && false !== strpos($r['body'], 'createdTime'));
}
$r = $run('GET', '/fog/api/v1/image?filter=' . rawurlencode('createdTime=2026-12-12T00:00:00Z,2026-12-13'), '', $img);
$t->check("v1 IN filter with one naive value is 422 (got {$r['status']})", 422 === $r['status']);
$r = $run('GET', '/fog/image?filter=' . rawurlencode('createdTime=2026-12-12 00:00:00'), '', $img);
$t->check("unversioned plain filter is unchanged (got {$r['status']})", 200 === $r['status']);
$r = $run('GET', '/fog/image?filter=' . rawurlencode('createdTime=2026-12-12T00:00:00Z'), '', $img);
$t->check("unversioned plain filter with a zone is not refused (got {$r['status']})", 200 === $r['status']);

// ------------------------------------------- server-owned round trip (Tokyo)

// Boundary 2026-12-01 00:00:00 UTC, prior zone Tokyo. lastping is a
// server-owned DATETIME. Stored before the boundary, it reads as Tokyo local
// time, so GET shows 03:00Z for the stored 12:00.
$tokyo = ['SNAP_EPOCH' => 'Asia/Tokyo|2026-12-01 00:00:00', 'SNAP_V1_CLASS' => 'host'];
$pre = $tokyo + ['SNAP_V1_LASTPING' => '2026-11-30 12:00:00'];
$g = $run('GET', '/fog/api/v1/host/1', '', $pre);
$shown = json_decode($g['body'], true)['lastping'] ?? 'MISSING';
$t->check('Tokyo: the GET shows the stored pre-boundary lastping as UTC (got ' . json_encode($shown) . ')', '2026-11-30T03:00:00Z' === $shown);
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => $shown], $pre);
$t->check("Tokyo: PUT back what the GET showed is 200 (got {$r['status']} " . substr($r['body'], 0, 160) . ')', 200 === $r['status']);
$t->check('Tokyo: ... and lastping is not written', [] === $written($r, ':hostLastPing_set'));
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => '2026-11-30T04:00:00Z'], $pre);
$t->check("Tokyo: a changed lastping is 422 (got {$r['status']})", 422 === $r['status'] && 'validation.invalid' === $code($r));
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => '2026-11-30T12:00:00Z'], $pre);
$t->check('Tokyo: the stored text read as UTC is another instant: 422', 422 === $r['status']);
$post = $tokyo + ['SNAP_V1_LASTPING' => '2026-12-10 08:00:00'];
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => '2026-12-10T08:00:00Z'], $post);
$t->check("Tokyo: a value after the window round-trips (got {$r['status']})", 200 === $r['status']);
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => '2026-12-10T17:00:00+09:00'], $post);
$t->check('Tokyo: the same instant with an offset round-trips', 200 === $r['status']);
// A value inside the window shows as null: nothing but null is "unchanged".
$win = $tokyo + ['SNAP_V1_LASTPING' => '2026-12-01 05:00:00'];
$g = $run('GET', '/fog/api/v1/host/1', '', $win);
$t->check('Tokyo: a value in the window is shown as null', array_key_exists('lastping', json_decode($g['body'], true)) && null === json_decode($g['body'], true)['lastping']);
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => '2026-12-01T05:00:00Z'], $win);
$t->check("Tokyo: a value in the window is not 'unchanged' for a non-null body: 422 (got {$r['status']})", 422 === $r['status']);
$r = $run('PUT', '/fog/api/v1/host/1', ['lastping' => null], $win);
$t->check("Tokyo: null for the window value is unchanged: 200 (got {$r['status']})", 200 === $r['status']);
// Unversioned: the text compare is unchanged.
$r = $run('PUT', '/fog/host/1', ['lastping' => '2026-11-30 12:00:00'], $pre);
$t->check("unversioned: the stored text round-trips (got {$r['status']})", 200 === $r['status']);
$r = $run('PUT', '/fog/host/1', ['lastping' => '2026-11-30 13:00:00'], $pre);
$t->check("unversioned: another text is 400 (got {$r['status']})", 400 === $r['status']);

// ------------------------------------------------ a broken epoch fails closed

foreach (
    [
        'an empty prior zone' => '|2026-12-01 00:00:00',
        'a prior zone PHP does not know' => 'Not/AZone|2026-12-01 00:00:00',
        'an unreadable boundary' => 'Asia/Tokyo|garbage',
    ] as $label => $epoch
) {
    $env = ['SNAP_EPOCH' => $epoch, 'SNAP_V1_CLASS' => 'host', 'SNAP_V1_DEPLOYED' => '2026-12-12 14:03:00'];
    $r = $run('GET', '/fog/api/v1/host/1', '', $env);
    $b = json_decode($r['body'], true);
    $t->check("broken epoch ($label): the DATETIME is null (got " . json_encode($b['deployed'] ?? 'MISSING') . ')', is_array($b) && array_key_exists('deployed', $b) && null === $b['deployed']);
    $t->check("broken epoch ($label): the TIMESTAMP is UTC (got " . json_encode($b['createdTime'] ?? 'MISSING') . ')', '2026-12-12T14:03:00Z' === ($b['createdTime'] ?? ''));
    $u = $run('GET', '/fog/host/1', '', $env);
    $ub = json_decode($u['body'], true);
    $t->check("broken epoch ($label): the unversioned read is the stored text", is_array($ub) && '2026-12-12 14:03:00' === ($ub['deployed'] ?? null));
}
$env = ['SNAP_EPOCH' => 'Asia/Tokyo|2026-12-01 00:00:00', 'SNAP_V1_CLASS' => 'host', 'SNAP_V1_DEPLOYED' => '2026-12-12 14:03:00'];
$r = $run('GET', '/fog/api/v1/host/1', '', $env);
$t->check('a healthy epoch still shows the DATETIME', '2026-12-12T14:03:00Z' === (json_decode($r['body'], true)['deployed'] ?? ''));

$t->finish();
