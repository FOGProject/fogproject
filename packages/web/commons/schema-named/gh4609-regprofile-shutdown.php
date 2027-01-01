<?php
/**
 * "Shutdown after deployment" of a registration profile (#4609). The task that
 * the profile makes ends with a shutdown, not with a reboot.
 */
return [
    'id' => 'gh4609-regprofile-shutdown',
    'run' => function (): array {
        return [
            static function () {
                $columns = \FOG\Db\DatabaseManager::getColumns(
                    'regProfiles',
                    'rpShutdown'
                );
                if ($columns > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query(
                    'ALTER TABLE `regProfiles` '
                    . 'ADD COLUMN `rpShutdown` TINYINT(1) NOT NULL DEFAULT 0'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
