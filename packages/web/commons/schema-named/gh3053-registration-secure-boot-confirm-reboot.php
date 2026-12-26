<?php

return [
    'id' => 'gh3053-registration-secure-boot-confirm-reboot',
    'requires' => ['gh3053-registration-secure-boot'],
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO globalSettings "
            . "(settingKey, settingDesc, settingValue, settingCategory) VALUES "
            . "('FOG_REGISTRATION_SB_CONFIRM_REBOOT', "
            . "'Require technician confirmation before rebooting after Secure Boot "
            . "registration enrollment. Older FOS versions still reboot automatically.', "
            . "'0', 'FOG Boot Settings')",
        ];
    },
];
