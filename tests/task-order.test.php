<?php

use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\TaskHandling\TaskOrder;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-order');
FogTestHarness::fakeDb();

$task = static function (int $id, int $typeID, string $time, int $state = 1, int $boot = 0): Task {
    return (new Task())
        ->set('hostID', 1)
        ->set('id', $id)
        ->set('typeID', $typeID)
        ->set('createdTime', $time)
        ->set('stateID', $state)
        ->set('bootTime', $boot);
};

$early = '2026-01-01 10:00:00';
$late = '2026-01-01 10:00:01';
$deploy = $task(10, TaskType::DEPLOY, $early);
$capture = $task(11, TaskType::CAPTURE, $late);
$snapin = $task(20, TaskType::SINGLE_SNAPIN, $early);
$runningSnapin = $task(20, TaskType::SINGLE_SNAPIN, $early, 3);
$runningDeploy = $task(10, TaskType::DEPLOY, $early, 3);
$armed = $task(11, TaskType::CAPTURE, $late, 1, 1767261600);
$cases = [
    'running snapin' => [[$deploy, $runningSnapin], false, 20, false],
    'running imaging' => [[$snapin, $runningDeploy], false, 10, false],
    'queued imaging' => [[$snapin, $deploy], false, 10, true],
    'queued capture' => [[$snapin, $capture], false, 11, true],
    'oldest imaging' => [[$capture, $deploy], false, 10, true],
    'creation time before ID' => [[$task(12, TaskType::DEPLOY, $late), $task(31, TaskType::CAPTURE, $early)], false, 31, true],
    'equal date' => [[$task(12, TaskType::DEPLOY, $early), $deploy], false, 10, true],
    'armed boot' => [[$deploy, $armed], false, 11, false],
    'job without parent' => [[$deploy], true, 0, false],
    'single snapin' => [[$snapin], false, 20, false],
    'single deploy' => [[$deploy], false, 10, true],
    'single capture' => [[$capture], false, 11, true],
    'empty' => [[], false, 0, false]
];
foreach ($cases as $name => [$tasks, $started, $id, $reboot]) {
    foreach ([$tasks, array_reverse($tasks)] as $input) {
        $next = TaskOrder::select($input, $started);
        if ($id !== (int)$next->get('id') || $reboot !== TaskOrder::requestsReboot($next)) {
            fwrite(STDERR, "Wrong task or reboot decision: $name\n");
            exit(1);
        }
    }
}
echo count($cases) . " task order cases passed\n";
FogTestHarness::verdict();
