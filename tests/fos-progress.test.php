<?php
/**
 * FosProgress: the numbers FOS posts to POST /fos/v1/task/progress.
 *
 * WHAT THIS PINS, against the fake database:
 *
 *   - parse() accepts the five required integers and the three optional
 *     fields, works out the percent from the bytes when none is sent, and
 *     takes a whole float such as 12.0 as an integer;
 *   - parse() refuses, with a reason naming the field: a missing field, a
 *     string, a negative number, a fraction, a value over its limit, more
 *     bytes done than in total, a percent out of range, a link speed of 0;
 *   - clock() writes HH:MM:SS as partclone does;
 *   - apply() writes the text the task list shows (the rate per minute in
 *     partclone's unit, the sizes, the times, the percent) and the link
 *     speed, and on a capture adds partition_bytes to the image size once;
 *   - apply() on a deploy never writes the image.
 *
 * Usage: php tests/fos-progress.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\TaskHandling\FosProgress;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';

FogTestHarness::boot('fos-progress');
// The fake rows carry only the columns these checks read.
error_reporting(E_ERROR | E_PARSE);
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$good = [
    'bytes_done' => 13421772800,
    'bytes_total' => 47458910208,
    'rate_bps' => 1808833,
    'elapsed_s' => 83,
    'remaining_s' => 257,
];

$r = FosProgress::parse($good);
$t->check('the five required fields parse', is_array($r) && 47458910208 === $r['bytes_total']);
$t->check(
    'the percent comes from the bytes when none is sent',
    is_array($r) && abs($r['percent'] - 28.28) < 0.01
);
$t->check(
    'the optional fields are null when absent',
    is_array($r) && null === $r['link_mbps'] && null === $r['partition_bytes']
);
$r = FosProgress::parse($good + ['percent' => 30, 'link_mbps' => 1000, 'partition_bytes' => 47458910208]);
$t->check(
    'percent, link_mbps and partition_bytes are taken when sent',
    is_array($r) && 30.0 === $r['percent'] && 1000 === $r['link_mbps'] && 47458910208 === $r['partition_bytes']
);
$r = FosProgress::parse(['elapsed_s' => 83.0] + $good);
$t->check('a whole float counts as an integer', is_array($r) && 83 === $r['elapsed_s']);
$r = FosProgress::parse(['bytes_done' => 0, 'bytes_total' => 0] + $good);
$t->check('no bytes in total is 0 percent, not a division by zero', is_array($r) && 0.0 === $r['percent']);

$bad = [
    'a missing field' => [array_diff_key($good, ['rate_bps' => 1]), 'rate_bps'],
    'a string' => [['bytes_done' => '100'] + $good, 'bytes_done'],
    'a negative number' => [['elapsed_s' => -1] + $good, 'elapsed_s'],
    'a fraction' => [['remaining_s' => 1.5] + $good, 'remaining_s'],
    'a whole float too big for an integer' => [['elapsed_s' => 18446744073709551616.0] + $good, 'elapsed_s'],
    'a byte count over 1 PiB' => [['bytes_total' => FosProgress::MAX_BYTES + 1] + $good, 'bytes_total'],
    'more bytes done than in total' => [['bytes_done' => 47458910209] + $good, 'bytes_done'],
    'a percent over 100' => [$good + ['percent' => 100.5], 'percent'],
    'a percent that is a string' => [$good + ['percent' => '50'], 'percent'],
    'a link speed of 0' => [$good + ['link_mbps' => 0], 'link_mbps'],
    'a partition size that is a string' => [$good + ['partition_bytes' => '1'], 'partition_bytes'],
];
foreach ($bad as $what => $spec) {
    $r = FosProgress::parse($spec[0]);
    $t->check(
        "$what is refused with a reason naming {$spec[1]}",
        is_string($r) && 0 === strpos($r, $spec[1])
    );
}

$t->check('clock() writes HH:MM:SS', '01:01:01' === FosProgress::clock(3661));
$t->check('clock() goes past 24 hours', '25:00:00' === FosProgress::clock(90000));

/**
 * Applies one report to task 7 and returns the writes, [table, params].
 *
 * @param int    $type      the task type
 * @param string $imageSize the image's stored size
 * @param array  $report    what parse() returned
 *
 * @return array
 */
function fpApply(int $type, string $imageSize, array $report): array
{
    global $db;
    $writes = [];
    $db->responder = function ($sql, $params) use ($type, $imageSize, &$writes) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return hostlessRow([
                'taskHostID' => 12,
                'taskTypeID' => $type,
                'taskTokenHash' => '',
                'imageSize' => $imageSize,
            ]);
        }
        if (0 === strpos($sql, 'SELECT `images`.*')) {
            return ['imageID' => 5, 'imageName' => 'win11-base', 'imageSize' => $imageSize];
        }
        if (preg_match('/^(INSERT INTO|UPDATE) `(\w+)`/', $sql, $m)
            && 'hookEvents' !== $m[2]
        ) {
            $writes[] = [$m[2], $params];
        }
        return null;
    };
    FosProgress::apply(new Task(7), $report);
    $db->responder = null;
    return $writes;
}

$report = FosProgress::parse($good + ['link_mbps' => 1000, 'partition_bytes' => 47458910208]);
$writes = fpApply(TaskType::CAPTURE, '', $report);
$tables = array_column($writes, 0);
$task = json_encode($writes[0][1] ?? []);
$t->check('a capture writes the task, then the image', ['tasks', 'images'] === $tables);
foreach ([
    'the rate per minute in partclone\'s unit' => '108.53 MB',
    'the elapsed time' => '00:01:23',
    'the remaining time' => '00:04:17',
    'the bytes done' => '12.50 GiB',
    'the bytes in total' => '44.20 GiB',
    'the percent' => '28.28',
    'the link speed' => '1000',
] as $what => $text) {
    $t->check("the task row carries $what ($text)", false !== strpos($task, $text));
}
$t->check(
    'the image size gets the partition size',
    false !== strpos(json_encode($writes[1][1] ?? []), '47458910208:')
);

$writes = fpApply(TaskType::CAPTURE, '1000:47458910208:', $report);
$t->check(
    'a partition size the image already lists is not added again',
    ['tasks'] === array_column($writes, 0)
);
$writes = fpApply(TaskType::CAPTURE, '147458910208:', $report);
$t->check(
    'a size that only contains the partition size as text is not taken for it',
    ['tasks', 'images'] === array_column($writes, 0)
);
$writes = fpApply(TaskType::DEPLOY, '', $report);
$t->check('a deploy never writes the image', ['tasks'] === array_column($writes, 0));

$t->finish();
