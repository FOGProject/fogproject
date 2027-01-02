<?php

use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;

return [
    'id' => 'gh4596-snapin-job-task',
    'requires' => [],
    'run' => static function (): array {
        return PDODB::readOrFail(static function (): array {
            $changes = [];
            if (0 === DatabaseManager::getColumns('snapinJobs', 'sjTaskID')) {
                $changes[] = 'ADD `sjTaskID` INT UNSIGNED NULL';
            }
            if (!DatabaseManager::hasIndex('snapinJobs', 'sjTaskID')) {
                $changes[] = 'ADD INDEX `sjTaskID` (`sjTaskID`)';
            }
            return $changes ? ['ALTER TABLE `snapinJobs` ' . implode(', ', $changes)] : [];
        });
    },
];
