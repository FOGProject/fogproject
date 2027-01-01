<?php
// A task must still require its archived source if that source is deleted.
return [
    'id' => 'gh3129-unicast-archive-generation',
    'requires' => ['gh3129-deployment-sources'],
    'run' => static function (): array {
        return [
            static function () {
                if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskArchiveGeneration')) {
                    return true;
                }
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $result = $db->query('ALTER TABLE `tasks` ADD COLUMN `taskArchiveGeneration` int(11) DEFAULT NULL');
                return false === $result->error ? true : (string)$db->error;
            },
        ];
    },
];
