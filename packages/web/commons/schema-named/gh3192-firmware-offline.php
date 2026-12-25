<?php

return [
    'id' => 'gh3192-firmware-offline',
    'requires' => [],
    'run' => static function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_FIRMWARECACHE_OFFLINE', 'Use local firmware metadata and CAB files only. "
            . "Disables LVFS requests and firmware CAB delivery from site storage nodes.', '0', 'Firmware')",
        ];
    },
];
