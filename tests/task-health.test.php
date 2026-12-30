<?php
/**
 * Task health evidence and the warning boundary, with a controlled clock.
 */

use FOG\TaskHandling\TaskHealth;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('task-health');
FogTestHarness::fakeDb();

$t = new FogChecks();
$attempt = str_repeat('a', 32);
$other = str_repeat('b', 32);
$progress = TaskHealth::getProgressState();
$queued = TaskHealth::getQueuedState();
$complete = TaskHealth::getCompleteState();
$event = static function (int $segment, int $sequence, bool $ended = false) use ($attempt): array {
    return ['attempt' => $attempt, 'segment' => $segment, 'sequence' => $sequence, 'ended' => $ended];
};
$seed = json_encode(['attempt' => $attempt]);
$assess = static function (?array $row, int $now, ?int $state = null) use ($progress): array {
    return TaskHealth::assess((string)json_encode($row), ($state ?? $progress) === $progress, $now);
};
$t->check('an existing row starts without a warning', null === TaskHealth::assess('', true, 2000)['warning']);
$begun = TaskHealth::advance($seed, $event(1, 1), null, 1000);
$t->check('receiver wait without any report', null === $assess($begun, 2000)['warning']);
$zero = TaskHealth::advance(json_encode($begun), $event(1, 2), ['bytes_done' => 0], 1020);
$t->check('a zero payload sample cannot establish transfer', null === $assess($zero, 2000)['warning']);
$running = TaskHealth::advance(json_encode($zero), $event(1, 3), ['bytes_done' => 1], 1040);
$t->check('exact boundary', null === $assess($running, 1639)['warning']
    && 'no_progress' === $assess($running, 1640)['warning']);
$t->check('silence has separate text', false !== strpos(TaskHealth::warningText(json_encode($running), true, 1640), 'No report since'));
$unchanged = TaskHealth::advance(json_encode($running), $event(1, 4), ['bytes_done' => 1, 'rate_bps' => 9], 1650);
$t->check('only the report time changes without new bytes', 1040 === $unchanged['lastProgress'] && 1650 === $unchanged['lastReport']
    && 'no_progress' === $assess($unchanged, 1650)['warning']
    && false === strpos(TaskHealth::warningText(json_encode($unchanged), true, 1650), 'No report since'));
$t->check('exact replay cannot refresh evidence', null === TaskHealth::advance(json_encode($unchanged), $event(1, 4), ['bytes_done' => 2], 1651));
$t->check('regression cannot refresh evidence', null === TaskHealth::advance(json_encode($unchanged), $event(1, 5), ['bytes_done' => 0], 1651));
$resumed = TaskHealth::advance(json_encode($unchanged), $event(1, 5), ['bytes_done' => 2, 'rate_bps' => 0], 1652);
$t->check('one more byte clears the warning even with a zero reported rate', null === $assess($resumed, 1652)['warning']
    && 0 === $assess($resumed, 1652)['lastProgressAgeSeconds']);
$ended = TaskHealth::advance(json_encode($resumed), $event(1, 6, true), null, 1660);
$t->check('end before verification or prompt suppresses warning without touching the report time', null === $assess($ended, 2300)['warning']
    && 1652 === $ended['lastReport']);
$t->check('a closed segment cannot resume', null === TaskHealth::advance(json_encode($ended), $event(1, 7), ['bytes_done' => 3], 1661));
$next = TaskHealth::advance(json_encode($ended), $event(2, 8), ['bytes_done' => 1], 1670);
$t->check('a new partition can restart its counter', 1670 === $next['lastProgress']
    && null === TaskHealth::advance(json_encode($next), $event(1, 9), ['bytes_done' => 10], 1680));
$t->check('old boot is refused after another admission',
    null === TaskHealth::advance(json_encode(['attempt' => $other]), $event(2, 9), ['bytes_done' => 2], 1680));
$t->check('queued, terminal and future timestamps do not warn',
    null === $assess($running, 2200, $queued)['warning']
    && null === $assess($running, 2200, $complete)['warning']
    && null === $assess($running, 1039)['warning']);
$t->check('partial or incorrectly typed events are refused',
    null === TaskHealth::parse(['attempt' => $attempt])
    && null === TaskHealth::parse(array_replace($event(1, 1), ['sequence' => '1']))
    && $event(1, 1) === TaskHealth::parse($event(1, 1)));

$participants = array_fill(0, 1000, $running);
$warnings = 0;
foreach ($participants as $index => $participant) {
    if ($index % 2 === 0) {
        $participant = TaskHealth::advance(json_encode($participant), $event(1, 4), ['bytes_done' => 2], 1640);
    }
    $warnings += (int)('no_progress' === $assess($participant, 1640)['warning']);
}
$t->check('a simulated receiver fleet only warns for rows that did not advance', 500 === $warnings);
$t->finish();
