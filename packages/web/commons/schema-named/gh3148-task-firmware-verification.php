<?php
// Preparation and final observation for a single deployment attempt.
return [
    'id' => 'gh3148-task-firmware-verification',
    'requires' => ['gh3148-firmware-version-format'],
    'run' => static function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskFirmwareVerification')) {
            return [];
        }
        return ['ALTER TABLE `tasks` ADD COLUMN `taskFirmwareVerification` longtext DEFAULT NULL'];
    },
];
