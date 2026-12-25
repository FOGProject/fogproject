<?php
// Preserve the format reported by fwupd. Existing rows have no known format.
return [
    'id' => 'gh3148-firmware-version-format',
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('hostFirmware', 'hfVersionFormat')) {
            return [];
        }
        return [
            "ALTER TABLE `hostFirmware` ADD COLUMN `hfVersionFormat` varchar(32) NOT NULL DEFAULT ''",
        ];
    },
];
