<?php
// '1' when FOG_FIRMWARE_WITH_DEPLOY, and no person, set taskFirmwareFirst
// (#3147). Such a deploy does not wait for the firmware window or limit.
return [
    'id' => 'gh3147-task-firmware-by-setting',
    'requires' => ['gh3147-firmware-with-deploy'],
    'run' => static function (): array {
        return [
            static function () {
                if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskFirmwareBySetting')) {
                    return true;
                }
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $result = $db->query('ALTER TABLE `tasks` ADD COLUMN `taskFirmwareBySetting` tinyint(1) NOT NULL DEFAULT 0');
                return false === $result->error ? true : (string)$db->error;
            },
        ];
    },
];
