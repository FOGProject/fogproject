<?php
// The description of FOG_FIRMWARE_WITH_DEPLOY with its third value, after
// (#3147). The text holds no apostrophe: the SQL is a single-quoted literal.
return [
    'id' => 'gh3147-firmware-after-deploy',
    'requires' => ['gh3147-firmware-with-deploy'],
    'run' => static function (): array {
        return [
            "UPDATE `globalSettings` SET `settingDesc`="
            . "'Whether a deploy also updates firmware. before installs the "
            . "approved firmware updates before every Deploy task of a "
            . "registered host, wherever the task starts. A failed or "
            . "unavailable update does not stop the deploy. Outside the "
            . "firmware window, or at the limit of firmware updates at once, "
            . "the deploy does not wait: it goes on without the firmware step. "
            . "The limit counts each running deploy that updates firmware "
            . "first, also while it writes the image. Multicast, Deploy - No "
            . "Snapins, Deploy - Debug, WIM images and unregistered computers "
            . "are not included. after gives the host a Firmware Update task "
            . "of its own when a deploy completes or fails. It runs before the "
            . "final reboot or shutdown when firmware updates may start then; "
            . "if not, it is scheduled for the next time they may. Multicast "
            . "and Deploy - No Snapins are included. Deploy - Debug, WIM "
            . "images and unregistered computers are not. off updates firmware "
            . "only when the person who starts the deploy asks for it. "
            . "(Default off)' WHERE `settingKey`='FOG_FIRMWARE_WITH_DEPLOY' "
            // A later step can change the text. A second run leaves that.
            . "AND `settingDesc` NOT LIKE '%after gives%'",
        ];
    },
];
