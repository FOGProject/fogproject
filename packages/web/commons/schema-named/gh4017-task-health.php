<?php
/**
 * Native transfer observations for the active execution of a deployment.
 */
return [
    'id' => 'gh4017-task-health',
    'requires' => [],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskHealthEvidence')) {
            return [];
        }
        return ['ALTER TABLE `tasks` ADD COLUMN `taskHealthEvidence` varchar(512) DEFAULT NULL'];
    },
];
