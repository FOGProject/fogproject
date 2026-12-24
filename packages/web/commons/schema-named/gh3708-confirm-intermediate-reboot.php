<?php

return [
    'id' => 'gh3708-confirm-intermediate-reboot',
    'requires' => ['gh3053-registration-secure-boot-confirm-reboot'],
    'run' => function (): array {
        return [
            "UPDATE globalSettings SET settingDesc = "
            . "'Require technician confirmation before an intermediate reboot "
            . "for Secure Boot enrollment, firmware updates, or firmware "
            . "preparation before deployment. Scheduled and group tasks wait "
            . "at each affected computer. Requires compatible FOS.' "
            . "WHERE settingKey = 'FOG_REGISTRATION_SB_CONFIRM_REBOOT'",
        ];
    },
];
