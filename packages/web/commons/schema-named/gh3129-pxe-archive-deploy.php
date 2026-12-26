<?php
// Keep archive selection opt-in on both PXE deploy entries.
return [
    'id' => 'gh3129-pxe-archive-deploy',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_PXE_ARCHIVE_DEPLOY','Allow archived image generation selection "
            . "in the PXE deploy menu. Current remains the default. (Default off)',"
            . "'0','FOG Boot Settings')",
        ];
    },
];
