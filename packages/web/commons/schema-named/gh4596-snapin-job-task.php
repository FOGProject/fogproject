<?php

use FOG\Base\FOGBase;

return [
    'id' => 'gh4596-snapin-job-task',
    'requires' => [],
    'run' => static function (): array {
        $columns = FOGBase::$DB->query(
            "SHOW COLUMNS FROM `snapinJobs` LIKE 'sjTaskID'"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return $columns ? [] : [
            'ALTER TABLE `snapinJobs` ADD `sjTaskID` INT UNSIGNED NULL, ADD INDEX `sjTaskID` (`sjTaskID`)'
        ];
    },
];
