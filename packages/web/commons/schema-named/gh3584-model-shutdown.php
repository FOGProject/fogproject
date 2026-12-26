<?php
/**
 * "Shut down after deploy" of a hardware model (#3584). Deploy by Hardware
 * Model sets the shutdown flag of its task from it. It replaces the Capone
 * setting of the same name, which gh3584-retire-capone copies to the models
 * it makes.
 */
return [
    'id' => 'gh3584-model-shutdown',
    'requires' => ['gh2651-hardware-models'],
    'run' => function (): array {
        return [
            static function () {
                $columns = \FOG\Db\DatabaseManager::getColumns(
                    'hardwareModels',
                    'hwmShutdown'
                );
                if ($columns > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query(
                    'ALTER TABLE `hardwareModels` '
                    . 'ADD COLUMN `hwmShutdown` TINYINT(1) NOT NULL DEFAULT 0'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
