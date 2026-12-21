<?php

return [
    'id' => 'gh3205-other-tag-labels',
    'requires' => [],
    'run' => static function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_OTHER_TAG_1_LABEL', 'Display label for Other Tag #1. "
            . "Leave blank to use the default label.', '', 'General Settings'), "
            . "('FOG_OTHER_TAG_2_LABEL', 'Display label for Other Tag #2. "
            . "Leave blank to use the default label.', '', 'General Settings')",
        ];
    },
];
