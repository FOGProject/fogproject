<?php

return [
    'id' => 'gh3157-web-logo',
    'requires' => [],
    'run' => static function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_WEB_LOGO', 'Organization logo for the login page and sidebar. "
            . "Upload PNG or JPEG up to 2 MiB and 2048 pixels per side. "
            . "Remove the logo to restore the default branding.', '', 'Rebranding')",
        ];
    },
];
