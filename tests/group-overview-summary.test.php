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
 * The dashboard rework adds the pure row shaping: the online label per host
 * (NULL is "not checked", ping off is "off"), the current task text, the
 * progress bar for a running imaging task only, the primary MAC, the recent
 * deploy rows, and FOGPageRender::renderStatTiles() staying byte-identical
 * when a tile has no id.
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
    'getOverview() reads hosts with getIds([id, name, imageID, pingstatus,'
        . ' ip, deployed])',
    1 === preg_match(
        "#Route::getIds\(\s*'host',\s*\['id' => \\\$ids\],\s*"
        . "\['id', 'name', 'imageID', 'pingstatus', 'ip', 'deployed'\]\s*\)#",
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

// ---------------------------------------------------------------------------
// The dashboard's row shaping (#2253).

// Online label from the ping code. Ping off wins over any code.
check(
    'ping state: off wins over a code',
    'off' === GroupManagement::overviewPingState(0, false),
    $fails,
    $checks
);
check(
    'ping state: NULL is unknown (Not checked)',
    'unknown' === GroupManagement::overviewPingState(null, true),
    $fails,
    $checks
);
check(
    'ping state: empty string is unknown',
    'unknown' === GroupManagement::overviewPingState('', true),
    $fails,
    $checks
);
check(
    'ping state: code 0 is online',
    'online' === GroupManagement::overviewPingState(0, true),
    $fails,
    $checks
);
check(
    'ping state: ECONNREFUSED is online',
    'online' === GroupManagement::overviewPingState(
        SOCKET_ECONNREFUSED,
        true
    ),
    $fails,
    $checks
);
check(
    'ping state: ETIMEDOUT is offline',
    'offline' === GroupManagement::overviewPingState(SOCKET_ETIMEDOUT, true),
    $fails,
    $checks
);

// Current task. Deploy is type 1 (imaging); Inventory is type 10.
$typeNames = [1 => 'Deploy', 10 => 'Inventory'];
function overviewTestTask($task)
{
    global $typeNames, $progressState;
    return GroupManagement::overviewHostTask(
        $task,
        $typeNames,
        [0, 1, 2],
        $progressState,
        [1, 2, 8]
    );
}
check('no task row gives null', null === overviewTestTask(null), $fails, $checks);
check(
    'a state that is neither queued nor running gives null',
    null === overviewTestTask(
        ['typeID' => 1, 'stateID' => 4, 'percent' => '', 'pct' => 0]
    ),
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 1, 'stateID' => 1, 'percent' => '50', 'pct' => 50]);
check(
    'queued imaging task: name and state, no progress',
    ['type' => 'Deploy', 'state' => 'queued', 'progress' => null] === $t,
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 1, 'stateID' => 3, 'percent' => '42', 'pct' => 7]);
check(
    'running imaging task: progress from the percent text',
    'running' === $t['state'] && 42 === $t['progress'],
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 1, 'stateID' => 3, 'percent' => '', 'pct' => 7]);
check(
    'running imaging task: pct is the fallback',
    7 === $t['progress'],
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 1, 'stateID' => 3, 'percent' => '250', 'pct' => 0]);
check(
    'progress is clamped to 100',
    100 === $t['progress'],
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 10, 'stateID' => 3, 'percent' => '50', 'pct' => 50]);
check(
    'running non-imaging task: no progress bar',
    'Inventory' === $t['type'] && null === $t['progress'],
    $fails,
    $checks
);
$t = overviewTestTask(['typeID' => 99, 'stateID' => 1, 'percent' => '', 'pct' => 0]);
check(
    'an unknown task type falls back to its id',
    '#99' === $t['type'],
    $fails,
    $checks
);

// Primary MAC: the flagged row wins, else the first row.
$macs = GroupManagement::overviewPrimaryMacs(
    [
        ['hostID' => 1, 'mac' => 'aa', 'primary' => '0'],
        ['hostID' => 1, 'mac' => 'bb', 'primary' => '1'],
        ['hostID' => 2, 'mac' => 'cc', 'primary' => '0'],
        ['hostID' => 2, 'mac' => 'dd', 'primary' => '0'],
    ]
);
check(
    'primary MAC: the flagged row wins, else the first',
    ['bb', 'cc'] === [$macs[1], $macs[2]],
    $fails,
    $checks
);

// Host rows: every member, pending or not, gets a row.
$rows = GroupManagement::overviewHostRows(
    [
        ['id' => 1, 'name' => 'pc1', 'imageID' => 5, 'ip' => '10.0.0.1',
            'pingstatus' => 0, 'deployed' => '2026-01-02 03:04'],
        ['id' => 2, 'name' => 'pc2', 'imageID' => 0, 'ip' => '',
            'pingstatus' => null, 'deployed' => ''],
    ],
    [1 => 'aa:bb'],
    [2 => ['typeID' => 1, 'stateID' => 3, 'percent' => '60', 'pct' => 60]],
    $typeNames,
    $names,
    [0, 1, 2],
    $progressState,
    [1],
    true
);
check(
    'host rows: one per member, in order',
    2 === count($rows) && 'pc1' === $rows[0]['name'] && 'pc2' === $rows[1]['name'],
    $fails,
    $checks
);
check(
    'host row 1: mac, image name, online, no task',
    'aa:bb' === $rows[0]['mac'] && 'Win11' === $rows[0]['image']
        && 'online' === $rows[0]['ping'] && null === $rows[0]['task'],
    $fails,
    $checks
);
check(
    'host row 2: no mac, No image, Not checked, running with progress',
    '' === $rows[1]['mac'] && 'No image' === $rows[1]['image']
        && 'unknown' === $rows[1]['ping']
        && 60 === $rows[1]['task']['progress'],
    $fails,
    $checks
);
$off = GroupManagement::overviewHostRows(
    [['id' => 1, 'name' => 'pc1', 'imageID' => 5, 'pingstatus' => 0]],
    [],
    [],
    [],
    $names,
    [0, 1, 2],
    $progressState,
    [1],
    false
);
check(
    'host rows with ping off say off, not online',
    'off' === $off[0]['ping'],
    $fails,
    $checks
);

// Recent tasks: only the three final states, mapped to a key.
$recent = GroupManagement::overviewRecentRows(
    [
        ['time' => 't1', 'host' => 'a', 'type' => 'Deploy', 'image' => 'W',
            'stateID' => 4],
        ['time' => 't2', 'host' => 'b', 'type' => 'Deploy', 'image' => 'W',
            'stateID' => 6],
        ['time' => 't3', 'host' => 'c', 'type' => 'Deploy', 'image' => 'W',
            'stateID' => 5],
        ['time' => 't4', 'host' => 'd', 'type' => 'Deploy', 'image' => 'W',
            'stateID' => 3],
    ],
    4,
    6,
    5
);
check(
    'recent rows: complete, failed, canceled; a running state is dropped',
    ['complete', 'failed', 'canceled'] === array_column($recent, 'state')
        && 3 === count($recent),
    $fails,
    $checks
);

// renderStatTiles(): the whole markup of a tile with no id, with the gap for
// tiles that wrap to a second row. An id lands on the value element, escaped.
$plain = '<div class="row row-gap-3"><div class="col-sm-6 col-md-3"><div class="card '
    . 'card-danger card-outline"><div class="card-body text-center">'
    . '<h3 class="mb-0">3</h3><p class="mb-0 text-muted">A</p></div></div>'
    . '</div></div>';
check(
    'renderStatTiles without id: the whole markup',
    $plain === GroupManagement::renderStatTiles(
        [['value' => 3, 'label' => 'A', 'warn' => true]],
        3
    ),
    $fails,
    $checks
);
check(
    'renderStatTiles with an id puts it, escaped, on the h3',
    false !== strpos(
        GroupManagement::renderStatTiles(
            [['id' => 'x"y', 'value' => 1, 'label' => 'A']]
        ),
        '<h3 class="mb-0" id="x&quot;y">1</h3>'
    ),
    $fails,
    $checks
);
check(
    'renderStatTiles with an empty href: the markup of a tile without one',
    $plain === GroupManagement::renderStatTiles(
        [['value' => 3, 'label' => 'A', 'warn' => true, 'href' => '']],
        3
    ),
    $fails,
    $checks
);
check(
    'renderStatTiles with an href: the label is the link, escaped, and covers the card',
    str_replace(
        '>A</p>',
        '><a class="stretched-link" href="?a=1&amp;b=%22&quot;&gt;">A</a></p>',
        $plain
    ) === GroupManagement::renderStatTiles(
        [['value' => 3, 'label' => 'A', 'warn' => true, 'href' => '?a=1&b=%22">']],
        3
    ),
    $fails,
    $checks
);

// tabFields(): the third argument names the tab that opens.
$openTab = static function (...$open) {
    $tab = static function ($id) {
        return ['name' => $id, 'id' => $id, 'generator' => null];
    };
    $html = GroupManagement::tabFields(
        [$tab('one'), $tab('two'), ['tabs' => ['name' => 'More', 'tabData' => [$tab('three')]]]],
        false,
        ...$open
    );
    preg_match_all('/<div id="(\w+)" class="tab-pane fade show active"/', $html, $panes);
    preg_match_all('/<a class="[\w -]+ active" href="#(\w+)"/', $html, $links);
    return [$panes[1], $links[1]];
};
foreach ([
    'no name opens the first tab' => [[], 'one'],
    'an empty name opens the first tab' => [[''], 'one'],
    'a name that is no tab opens the first tab' => [['four'], 'one'],
    'a name opens that tab' => [['two'], 'two'],
    'a name opens a tab in a dropdown' => [['three'], 'three'],
] as $label => [$open, $wanted]) {
    check('tabFields: ' . $label, [[$wanted], [$wanted]] === $openTab(...$open), $fails, $checks);
}

// The quick-task confirm modal: exactly one on the page in every permission
// combination. renderInfoCard() drains the queued modal before the tabs are
// built, so a tab's own quick-task buttons queue one nobody prints.
$rc = new \ReflectionClass(GroupManagement::class);
$setStatic = function ($name, $value) use ($rc) {
    $p = $rc->getProperty($name);
    $p->setAccessible(true);
    $p->setValue(null, $value);
};
$getStatic = function ($name) use ($rc) {
    $p = $rc->getProperty($name);
    $p->setAccessible(true);
    return $p->getValue();
};
// processEvent() looks up the known event names in the DB on first use, and
// this test has no DB. Mark the one event the card fires as known.
$ke = new \ReflectionProperty(\FOG\Base\HookManager::class, 'knownEvents');
$ke->setAccessible(true);
$ke->setValue(null, ['EDIT_INFO_DATA' => true]);
$infoCard = function () use ($rc) {
    // Notes only: the info card draws, and drains the queue.
    $page = $rc->newInstanceWithoutConstructor();
    $page->notes = ['Group' => 'g'];
    $page->noteSources = [];
    $page->noteActions = '';
    $m = $rc->getMethod('renderInfoCard');
    $m->setAccessible(true);
    ob_start();
    $m->invoke($page);
    return ob_get_clean();
};
$takeTab = $rc->getMethod('takeTabQuickTaskModal');
$takeTab->setAccessible(true);

// Case 1: a card button survived, so the card printed the modal. The tab's
// queued copy must be dropped, and nothing stays queued.
$setStatic('_quickTaskModalPrinted', false);
$setStatic('_infoCardModals', '<div id="MODAL"></div>');
$card = $infoCard();
check(
    'info card prints the queued modal',
    1 === substr_count($card, 'id="MODAL"'),
    $fails,
    $checks
);
$setStatic('_infoCardModals', '<div id="MODAL"></div>'); // the tab's button
check(
    'card printed it: the tab prints none',
    '' === $takeTab->invoke(null),
    $fails,
    $checks
);
check(
    'card printed it: nothing is left queued',
    '' === $getStatic('_infoCardModals'),
    $fails,
    $checks
);

// Case 2: no card button survived, so the card printed none. The tab prints
// the one its buttons need, once.
$setStatic('_quickTaskModalPrinted', false);
$setStatic('_infoCardModals', '');
$card = $infoCard();
check(
    'no card button: the info card prints no modal',
    false === strpos($card, 'id="MODAL"'),
    $fails,
    $checks
);
$setStatic('_infoCardModals', '<div id="MODAL"></div>'); // the tab's button
check(
    'card printed none: the tab prints one',
    '<div id="MODAL"></div>' === $takeTab->invoke(null),
    $fails,
    $checks
);
check(
    'card printed none: nothing is left queued',
    '' === $getStatic('_infoCardModals'),
    $fails,
    $checks
);
$setStatic('_infoCardModals', '<div id="MODAL"></div>');
check(
    'a second tab call does not print a second modal',
    '' === $takeTab->invoke(null),
    $fails,
    $checks
);
$setStatic('_infoCardModals', '');
$setStatic('_quickTaskModalPrinted', false);

// The new JSON keys are in the payload getOverview() sends.
foreach (['hosts', 'profiles', 'recent'] as $key) {
    check(
        "getOverview() sets \$data['$key']",
        false !== strpos($body, "\$data['$key']"),
        $fails,
        $checks
    );
}

if ($fails) {
    echo "FAIL: group overview summary\n";
    foreach ($fails as $f) {
        echo "  - $f\n";
    }
    FogTestHarness::verdict(1);
}
echo "PASS: group overview summary ($checks checks)\n";
FogTestHarness::verdict(0);
