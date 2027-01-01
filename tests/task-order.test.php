<?php

namespace FOG\Base {
    class FOGBase
    {
    }
}

namespace FOG\Items {
    class TaskState
    {
        public static function getCheckedInState(): int
        {
            return 2;
        }

        public static function getProgressState(): int
        {
            return 3;
        }
    }

    class Task
    {
        private $fields;

        public function __construct(array $fields = [])
        {
            $this->fields = $fields;
        }

        public function get(string $field)
        {
            return $this->fields[$field] ?? 0;
        }

        public function isValid(): bool
        {
            return (int)$this->get('id') > 0;
        }

        public function isSnapinTasking(): bool
        {
            return $this->get('type') === 'snapin';
        }

        public function isCapture(): bool
        {
            return $this->get('type') === 'capture';
        }

        public function isDeploy(): bool
        {
            return $this->get('type') === 'deploy';
        }

        public function isInitNeededTasking(): bool
        {
            return $this->isDeploy() || $this->isCapture();
        }
    }
}

namespace {
    use FOG\Items\Task;
    use FOG\TaskHandling\TaskOrder;

    require __DIR__ . '/../packages/web/src/TaskHandling/TaskOrder.php';

    $task = static function (int $id, string $type, string $time, int $state = 1, int $boot = 0): Task {
        return new Task([
            'id' => $id,
            'type' => $type,
            'createdTime' => $time,
            'stateID' => $state,
            'bootTime' => $boot
        ]);
    };
    $early = '2026-01-01 10:00:00';
    $late = '2026-01-01 10:00:01';
    $deploy = $task(10, 'deploy', $early);
    $capture = $task(11, 'capture', $late);
    $snapin = $task(20, 'snapin', $early);
    $runningSnapin = $task(20, 'snapin', $early, 3);
    $runningDeploy = $task(10, 'deploy', $early, 3);
    $armed = $task(11, 'capture', $late, 1, 1767261600);
    $cases = [
        'running snapin' => [[$deploy, $runningSnapin], false, 20, false],
        'running imaging' => [[$snapin, $runningDeploy], false, 10, false],
        'queued imaging' => [[$snapin, $deploy], false, 10, true],
        'queued capture' => [[$snapin, $capture], false, 11, true],
        'oldest imaging' => [[$capture, $deploy], false, 10, true],
        'creation time before ID' => [[$task(12, 'deploy', $late), $task(31, 'capture', $early)], false, 31, true],
        'equal date' => [[$task(12, 'deploy', $early), $deploy], false, 10, true],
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
}
