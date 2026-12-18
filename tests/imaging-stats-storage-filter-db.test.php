<?php
/**
 * ImagingStats::runsPerDayByKind() narrowed to one storage group or node.
 *
 * The Storage Group and Storage Node Overview pages chart one group's or one
 * node's imaging runs. This runs the REAL statement against a scratch
 * MariaDB, with taskLog created from the manifest (schema 516 columns
 * included), and checks the fold rule:
 *
 *   - A run is several taskLog rows sharing a taskID. Its queued rows carry
 *     no node; the node is set at check-in. A run whose node appears only on
 *     a LATER row counts on its START day, not on the day of that row.
 *   - A run on another node (or another group) is not counted.
 *   - A run whose ids are NULL (before step 516, task gone) is not counted by
 *     any group or node filter, and still is by no filter.
 *   - A run whose only rows are cancellations stays out, filter or not.
 *   - A filter holding both keys, no key or an unknown key is refused, and
 *     so is a null, zero, negative or non-numeric id.
 *   - The host scope still applies beside the storage filter.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33141' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/imaging-stats-storage-filter-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\ImagingStats;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP imaging stats storage filter: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('imaging-stats-storage-filter-db');
$fake = FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_imgstats_storage_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$pdo = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("DROP DATABASE IF EXISTS `$db`");
$pdo->exec("CREATE DATABASE `$db`");
$pdo->exec("USE `$db`");
$pdo->exec("SET time_zone = '+00:00'");
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['taskLog']['create']));

// The statements for taskLog run on the real connection; everything else the
// page layer asks (settings, hooks) is answered by the fake.
$fake->responder = function ($sql, $binds) use ($pdo) {
    if (false === strpos($sql, 'taskLog')) {
        return null;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($binds);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
};

$cancel = (int)\FOG\Items\TaskState::getCancelledState();
$queued = 1;
$progress = 3;
$deploy = 1;
$pdo->exec("SET SESSION sql_mode = ''");
// [taskID, state, createTime, group, node, host]
$rows = [
    // Run 1: queued rows with no node on 03-02, the node arrives on 03-03.
    [1, $queued, '2026-03-02 09:00:00', null, null, 10],
    [1, $progress, '2026-03-03 09:00:00', 5, 6, 10],
    [1, $progress, '2026-03-03 09:30:00', 5, 6, 10],
    // Run 2: group 5, another node, on 03-04.
    [2, $queued, '2026-03-04 09:00:00', null, null, 11],
    [2, $progress, '2026-03-04 09:10:00', 5, 7, 11],
    // Run 3: another group and node, on 03-04.
    [3, $progress, '2026-03-04 10:00:00', 9, 9, 10],
    // Run 4: ids NULL (step 516 could not resolve it), on 03-05.
    [4, $queued, '2026-03-05 09:00:00', null, null, 10],
    [4, $progress, '2026-03-05 09:10:00', null, null, 10],
    // Run 5: only cancellations, names node 6, on 03-05.
    [5, $cancel, '2026-03-05 11:00:00', 5, 6, 10],
    // Run 6: group 5 node 6 but a host the scope will hide, on 03-05.
    [6, $progress, '2026-03-05 12:00:00', 5, 6, 99],
];
foreach ($rows as $i => $r) {
    $stmt = $pdo->prepare(
        'INSERT INTO `taskLog` (`taskID`, `taskStateID`, `createTime`, '
        . '`logImageName`, `logHostID`, `logTaskTypeID`, '
        . '`logStorageGroupID`, `logStorageNodeID`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$r[0], $r[1], $r[2], 'Lab', $r[5], $deploy, $r[3], $r[4]]);
}

$utc = new \DateTimeZone('UTC');
$start = new \DateTimeImmutable('2026-03-01 00:00:00', $utc);
$end = new \DateTimeImmutable('2026-03-06 23:59:59', $utc);
$days = [
    '2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05',
    '2026-03-06'
];
// The deploy series, as date => count, for one filter.
$series = function ($group, $node, $host = null) use ($start, $end, $days) {
    $out = ImagingStats::runsPerDayByKind(
        $start,
        $end,
        null,
        null,
        $host,
        null !== $group ? ['group' => $group]
            : (null !== $node ? ['node' => $node] : null)
    );
    $byDay = array_combine($days, array_column($out['deploy'], 'count'));
    // The other kinds hold nothing: every run is a deploy.
    $rest = 0;
    foreach (['capture', 'multicast', 'other'] as $kind) {
        $rest += array_sum(array_column($out[$kind], 'count'));
    }
    return [array_map('intval', $byDay), $rest];
};
$zero = array_fill_keys($days, 0);
$failures = [];
$expect = function ($label, $got, $want) use (&$failures) {
    if ($got !== $want) {
        $failures[] = "$label: want " . json_encode($want) . ', got '
            . json_encode($got);
    }
};

// No filter: runs 1, 2, 3, 4 and 6 (run 5 is only cancellations), each on
// its start day. Run 1 is on 03-02, where its first, node-less row is.
list($all, $rest) = $series(null, null);
$expect('no filter', $all, array_merge($zero, [
    '2026-03-02' => 1, '2026-03-04' => 2, '2026-03-05' => 2
]));
$expect('no filter: no other kind', $rest, 0);

// Node 6: run 1 on its START day, though only its later rows name the node.
// Run 6 also names it. Run 5 (canceled) and run 4 (NULL) do not count.
list($node6, $rest) = $series(null, 6);
$expect('node 6', $node6, array_merge($zero, [
    '2026-03-02' => 1, '2026-03-05' => 1
]));
$expect('node 6: no other kind', $rest, 0);
// Node 7 sees only run 2.
list($node7) = $series(null, 7);
$expect('node 7', $node7, array_merge($zero, ['2026-03-04' => 1]));
// A node nothing used counts nothing.
list($node8) = $series(null, 8);
$expect('node 8', $node8, $zero);

// Group 5: runs 1, 2 and 6. Group 9: run 3 only.
list($group5) = $series(5, null);
$expect('group 5', $group5, array_merge($zero, [
    '2026-03-02' => 1, '2026-03-04' => 1, '2026-03-05' => 1
]));
list($group9) = $series(9, null);
$expect('group 9', $group9, array_merge($zero, ['2026-03-04' => 1]));

// The NULL-id run (run 4) is in no group and no node.
$sumAll = 0;
foreach ([5, 9] as $g) {
    $sumAll += array_sum($series($g, null)[0]);
}
$expect('groups 5 and 9 hold 4 of the 5 runs (run 4 is in none)', $sumAll, 4);

// Both keys at once are refused: no page needs the AND. An empty array and an
// unknown key are refused too, rather than counting every run.
foreach (
    [
        'both keys' => ['group' => 5, 'node' => 7],
        'no key' => [],
        'an unknown key' => ['host' => 5],
        'a null group id' => ['group' => null],
        'a null node id' => ['node' => null],
        'a zero id' => ['node' => 0],
        'a negative id' => ['group' => -1],
        'a non-numeric id' => ['group' => 'x']
    ] as $label => $bad
) {
    $threw = false;
    try {
        ImagingStats::runsPerDayByKind($start, $end, null, null, null, $bad);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $expect("a storage filter with $label throws", $threw, true);
}

// The host scope still applies beside the filter: host 99 is hidden.
list($scoped) = $series(null, 6, '`taskLog`.`logHostID` <> 99');
$expect('node 6 with host 99 hidden', $scoped, array_merge($zero, [
    '2026-03-02' => 1
]));

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

if ($failures) {
    fwrite(STDERR, "FAIL: imaging stats storage filter\n  - "
        . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  runsPerDayByKind filters by storage group and node over the whole run\n";
FogTestHarness::verdict(0);
