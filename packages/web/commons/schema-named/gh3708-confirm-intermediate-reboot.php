<?php

return [
    'id' => 'gh3708-confirm-intermediate-reboot',
    'requires' => ['gh3053-registration-secure-boot-confirm-reboot'],
    'run' => function (): array {
        return [
            "UPDATE globalSettings SET settingDesc = "
            . "'Require confirmation before intermediate Secure Boot and "
            . "firmware reboots on every computer. Scheduled and group tasks "
            . "wait at each affected client. If registration confirmation was "
            . "already enabled, firmware tasks now wait too.' "
            . "WHERE settingKey = 'FOG_REGISTRATION_SB_CONFIRM_REBOOT'",
        ];
    },
];
