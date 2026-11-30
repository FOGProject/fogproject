<?php
/**
 * The group Overview tab's numbers (#2253).
 *
 * GroupManagement::overviewSummary() is the one place that turns a group's
 * host rows, active tasks and image names into the counts the tab shows. It
 * is pure, so this calls it for real with no database. The rules pinned:
 *
 *   - Expected 0 means not set: no "missing" and no "over".
 *   - Missing and over are computed against the expected count.
 *   - With host lookup off, online and offline stay 0.
 *   - A refused connection counts as online (Ping::isAlive()).
 *   - A NULL or empty ping code is "not checked", not offline.
 *   - Queued and running tasks are told apart by task state.
 *   - Images are sorted by count, then name; image 0 is "No image".
 *
 * Usage: php tests/group-overview-summary.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\GroupManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('group-overview-summary');

$fails = [];
$checks = 0;
function check($what, $ok, &$fails, &$checks)
{
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
}

function host($id, $imageID, $ping)
{
    return ['id' => $id, 'imageID' => $imageID, 'pingstatus' => $ping];
}

// Task states as FOG ships them: 0-2 are queued, 3 is in progress. The
// summary takes them as input, so the test needs no hooks and no DB.
$queuedState = 1;
$progressState = 3;

function summary($hosts, $tasks, $names, $expected, $ping)
{
    global $progressState;
    return GroupManagement::overviewSummary(
        $hosts,
        $tasks,
        [0, 1, 2],
        $progressState,
        $names,
        $expected,
        $ping
    );
}
$names = [5 => 'Win11', 7 => 'Alpha'];
$hosts = [
    host(1, 5, 0),
    host(2, 5, SOCKET_ECONNREFUSED),
    host(3, 5, SOCKET_ETIMEDOUT),
    host(4, 7, null),
    host(5, 0, ''),
];

// Expected 0 is "not set".
$s = summary($hosts, [], $names, 0, true);
check('members counts the rows', 5 === $s['members'], $fails, $checks);
check('expected 0 reports no missing', 0 === $s['missing'], $fails, $checks);
check('expected 0 reports no over', 0 === $s['over'], $fails, $checks);

// Missing and over.
$s = summary($hosts, [], $names, 8, true);
check('8 expected, 5 members: 3 missing', 3 === $s['missing'], $fails, $checks);
check('8 expected: nothing over', 0 === $s['over'], $fails, $checks);
$s = summary($hosts, [], $names, 3, true);
check('3 expected, 5 members: 2 over', 2 === $s['over'], $fails, $checks);
check('3 expected: nothing missing', 0 === $s['missing'], $fails, $checks);
$s = summary($hosts, [], $names, 5, true);
check(
    'exact match: no missing and no over',
    0 === $s['missing'] && 0 === $s['over'],
    $fails,
    $checks
);

// Ping on: online, offline, not checked.
$s = summary($hosts, [], $names, 0, true);
check('ping on is reported', true === $s['pingActive'], $fails, $checks);
check(
    'code 0 and ECONNREFUSED count online',
    2 === $s['online'],
    $fails,
    $checks
);
check('ETIMEDOUT counts offline', 1 === $s['offline'], $fails, $checks);
check('NULL and empty count unknown', 2 === $s['unknown'], $fails, $checks);

// Ping off.
$s = summary($hosts, [], $names, 0, false);
check('ping off is reported', false === $s['pingActive'], $fails, $checks);
check(
    'ping off leaves online, offline and unknown at 0',
    0 === $s['online'] && 0 === $s['offline'] && 0 === $s['unknown'],
    $fails,
    $checks
);

// Tasks: host 1 queued, 2 and 3 running, 9 is not a member.
$tasks = [
    1 => $queuedState,
    2 => $progressState,
    3 => $progressState,
    9 => $progressState,
];
$s = summary($hosts, $tasks, $names, 0, true);
check('one queued task', 1 === $s['queued'], $fails, $checks);
check(
    'two running tasks, a non-member ignored',
    2 === $s['running'],
    $fails,
    $checks
);

// Images: Win11 x3, Alpha x1, No image x1. Ties sort by name.
$s = summary($hosts, [], $names, 0, true);
$got = array_map(
    function ($i) {
        return $i['name'] . ':' . $i['count'];
    },
    $s['images']
);
check(
    'images sort by count then name, 0 is No image (got '
        . implode(',', $got) . ')',
    ['Win11:3', 'Alpha:1', 'No image:1'] === $got,
    $fails,
    $checks
);

// Empty group.
$s = summary([], [], [], 4, true);
check(
    'empty group: 0 members, 4 missing, no images',
    0 === $s['members'] && 4 === $s['missing'] && [] === $s['images'],
    $fails,
    $checks
);
check('empty group is not mixed', false === $s['mixedImages'], $fails, $checks);

// Mixed images: two rows or more, and "No image" is a row.
check(
    'mixed: Win11, Alpha and No image is mixed',
    true === summary($hosts, [], $names, 0, true)['mixedImages'],
    $fails,
    $checks
);
check(
    'mixed: one image alone is not mixed',
    false === summary([host(1, 5, 0), host(2, 5, 0)], [], $names, 0, true)
        ['mixedImages'],
    $fails,
    $checks
);
check(
    'mixed: one image plus No image is mixed',
    true === summary([host(1, 5, 0), host(2, 0, 0)], [], $names, 0, true)
        ['mixedImages'],
    $fails,
    $checks
);

// getOverview() must hand the summary the RAW hostPingCode and keyed image
// names. Route::getList() formats pingstatus as badge HTML ((int) of that is
// 0, "up") and pingstatuscode as (int) (NULL, "never pinged", becomes 0).
// Route::getIds() with one field returns a plain list, not an id => name map.
// Both shipped once and passed the pure cases above, so pin the read shape.
$src = file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/GroupManagement.php'
);
$start = strpos($src, 'public function getOverview()');
$end = false === $start ? false : strpos($src, "\n    }\n", $start);
$body = (false === $start || false === $end)
    ? ''
    : substr($src, $start, $end - $start);
check(
    'getOverview() reads hosts with getIds([id, imageID, pingstatus])',
    1 === preg_match(
        "#Route::getIds\(\s*'host',\s*\['id' => \\\$ids\],\s*"
        . "\['id', 'imageID', 'pingstatus'\]\s*\)#",
        $body
    ),
    $fails,
    $checks
);
check(
    'getOverview() does not read hosts through getList()',
    '' !== $body && 0 === preg_match("#getList\(\s*['\"]host['\"]#", $body),
    $fails,
    $checks
);
check(
    'getOverview() reads image id and name together',
    1 === preg_match(
        "#Route::getIds\(\s*'image',\s*\['id' => [^\]]+\],\s*"
        . "\['id', 'name'\]\s*\)#",
        $body
    ),
    $fails,
    $checks
);

if ($fails) {
    echo "FAIL: group overview summary\n";
    foreach ($fails as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo "PASS: group overview summary ($checks checks)\n";
exit(0);
