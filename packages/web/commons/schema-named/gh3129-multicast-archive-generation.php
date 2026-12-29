<?php
// A multicast session must keep requiring its archive if its source disappears.
return [
    'id' => 'gh3129-multicast-archive-generation',
    'requires' => ['gh3129-deployment-sources'],
    'run' => static function (): array {
        return [
            static function () {
                if (\FOG\Db\DatabaseManager::getColumns('multicastSessions', 'msArchiveGeneration')) {
                    return true;
                }
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $result = $db->query('ALTER TABLE `multicastSessions` ADD COLUMN `msArchiveGeneration` int(11) DEFAULT NULL');
                return false === $result->error ? true : (string)$db->error;
            },
        ];
    },
];
