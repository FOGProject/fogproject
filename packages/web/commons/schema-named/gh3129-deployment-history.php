<?php
// The history outlives the task, source, and archive.
return [
    'id' => 'gh3129-deployment-history',
    'requires' => ['gh3129-unicast-archive-generation', 'gh3129-multicast-archive-generation'],
    'run' => static function (): array {
        return [
            static function () {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                foreach ([
                    'logDeploySource' => 'varchar(8) DEFAULT NULL',
                    'logDeployGeneration' => 'int(11) DEFAULT NULL',
                ] as $column => $definition) {
                    if (\FOG\Db\DatabaseManager::getColumns('taskLog', $column)) {
                        continue;
                    }
                    $result = $db->query("ALTER TABLE `taskLog` ADD COLUMN `$column` $definition");
                    if (false !== $result->error) {
                        return (string)$db->error;
                    }
                }
                return true;
            },
        ];
    },
];
