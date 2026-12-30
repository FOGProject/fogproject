<?php
// The network boot menu can name the server. Off by default, so an upgrade
// shows nothing new. INSERT IGNORE keeps the value an admin set, and a second
// run changes nothing.
return [
    'id' => 'gh4175-boot-menu-server-name',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_IPXE_SHOW_SERVER','Show the server label (FOG_SERVER_LABEL), "
            . "host name and IP address at the bottom of the network boot menu, as "
            . "at the top of each page of the web interface. With your own background "
            . "picture or on a text-only screen, it is a line in the menu. Every "
            . "computer that can start the boot menu shows this text, also without a "
            . "sign-in. (Default off)','0','FOG Boot Settings')",
        ];
    },
];
