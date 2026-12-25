<?php

return [
    'id' => 'gh3157-web-brand-text',
    'requires' => ['gh3157-web-logo'],
    'run' => static function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_WEB_BRAND_TEXT', 'Brand text in the sidebar and the page title. "
            . "The organization logo takes its place in the sidebar when a logo is set. "
            . "Leave it empty to show no text.', 'FOG Project', 'Rebranding')",
        ];
    },
];
