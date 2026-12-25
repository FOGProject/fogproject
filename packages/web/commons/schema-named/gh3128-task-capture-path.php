<?php
// The storage pool that a capture task writes to, for its upload and its
// checkout (#3128). NULL keeps the legacy path of the node, so a task that
// exists already does not change. The step reads information_schema first, so
// a second run changes nothing.
return [
    'id' => 'gh3128-task-capture-path',
    'requires' => ['gh3128-storage-paths'],
    'run' => function (): array {
        $steps = [];
        if (!\FOG\Db\DatabaseManager::getColumns('tasks', 'taskCapturePathID')) {
            $steps[] = "ALTER TABLE `tasks` ADD COLUMN `taskCapturePathID` int(11) DEFAULT NULL";
        }
        $steps[] = static function () {
            return \FOG\Db\SchemaReconciler::applyConstraints(36);
        };
        return $steps;
    },
];
