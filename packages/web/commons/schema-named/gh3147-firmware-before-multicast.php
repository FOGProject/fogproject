<?php
// FOG_FIRMWARE_WITH_DEPLOY on before includes Multicast and Deploy - No
// Snapins (#3147). The new
// tasks column says where the host of such a deploy is: 0 before the firmware
// step, 1 in it, 2 joined to its session. The text holds no apostrophe: the
// SQL is a single-quoted literal.
return [
    'id' => 'gh3147-firmware-before-multicast',
    'requires' => ['gh3147-firmware-after-deploy', 'gh3147-task-firmware-by-setting'],
    'run' => static function (): array {
        return [
            static function () {
                if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskFirmwareStage')) {
                    return true;
                }
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $result = $db->query('ALTER TABLE `tasks` ADD COLUMN `taskFirmwareStage` tinyint(1) NOT NULL DEFAULT 0');
                return false === $result->error ? true : (string)$db->error;
            },
            "UPDATE `globalSettings` SET `settingDesc`="
            . "'Whether a deploy also updates firmware. before installs the "
            . "approved firmware updates before every Deploy, Deploy - No "
            . "Snapins and Multicast task of a registered host, wherever "
            . "the task starts. A failed or unavailable update does not stop "
            . "the deploy. Outside the "
            . "firmware window, or at the limit of firmware updates at once, "
            . "the deploy does not wait: it goes on without the firmware step. "
            . "The limit counts each running deploy that updates firmware "
            . "first, also while it writes the image. A multicast host updates "
            . "its firmware before it joins its session, and counts only until "
            . "it joins. The session waits for it no longer than for any slow "
            . "host, see FOG_UDPCAST_MAXWAIT. Deploy - Debug, WIM images "
            . "and unregistered computers are not included. "
            . "after gives the host a Firmware Update task "
            . "of its own when a deploy completes or fails. It runs before the "
            . "final reboot or shutdown when firmware updates may start then; "
            . "if not, it is scheduled for the next time they may. Multicast "
            . "and Deploy - No Snapins are included. Deploy - Debug, WIM "
            . "images and unregistered computers are not. off updates firmware "
            . "only when the person who starts the deploy asks for it. "
            . "(Default off)' WHERE `settingKey`='FOG_FIRMWARE_WITH_DEPLOY' "
            // Only the text before this step: a later step can change it.
            . "AND `settingDesc` LIKE '%every Deploy task of a registered host%'",
        ];
    },
];
