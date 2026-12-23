<?php
// FOG_FIRMWARE_WITH_DEPLOY (#3147): off or before, off by default, so an
// upgrade changes no behavior. INSERT IGNORE keeps an administrator's value
// if the step runs again. The description holds no apostrophe: the SQL is a
// single-quoted literal.
return [
    'id' => 'gh3147-firmware-with-deploy',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, "
            . "`settingCategory`) VALUES "
            . "('FOG_FIRMWARE_WITH_DEPLOY','Whether a deploy also updates "
            . "firmware. before installs the approved firmware updates before "
            . "every Deploy task of a registered host, wherever the task "
            . "starts. A failed or unavailable update does not stop the "
            . "deploy. The firmware window and the limit of firmware updates "
            . "at once apply, so a deploy waits for them. Multicast, Deploy - "
            . "No Snapins, WIM images and unregistered computers are not "
            . "included. off updates firmware only when the person who starts "
            . "the deploy asks for it. (Default off)','off','Firmware')",
        ];
    },
];
