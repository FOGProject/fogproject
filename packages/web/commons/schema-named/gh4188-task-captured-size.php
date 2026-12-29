<?php
/**
 * The partition sizes of a running capture, in the format of
 * `images`.`imageSize` and as long (#4188). NULL for a capture that checked in
 * before this step: its sizes go to the image. See Task::addCapturedSize().
 */
return [
    'id' => 'gh4188-task-captured-size',
    'requires' => [],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskCapturedSize')) {
            return [];
        }
        return ['ALTER TABLE `tasks` ADD COLUMN `taskCapturedSize` varchar(255) DEFAULT NULL'];
    },
];
