<?php
// The network boot menu can use the server color as its background. Off by
// default, so an upgrade changes no menu. INSERT IGNORE keeps the value an
// admin set, and a second run changes nothing.
return [
    'id' => 'gh4175-boot-menu-server-color',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_IPXE_USE_SERVER_COLOR','Use the server color (FOG_SERVER_COLOR) "
            . "as the background of the network boot menu. This does nothing when no "
            . "server color is set, or when FOG_IPXE_BG_FILE names your own picture. "
            . "While it is on, the other FOG_IPXE settings for colors and color "
            . "pairs are not used, except on a text-only screen. "
            . "Anyone who can reach the boot menu sees the color. (Default off)',"
            . "'0','FOG Boot Settings')",
        ];
    },
];
