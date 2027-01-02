<?php
/**
 * The `certificates` client module and its global switch (#4440, ADR 0073).
 * On by default: it does nothing until a certificate is granted.
 *
 * FOGBase::getGlobalModuleStatus() pairs the module names with the setting
 * values by position, so the setting must exist when the code names it.
 */
return [
    'id' => 'gh4440-certificates-module',
    'requires' => ['gh4440-certificates'],
    'run' => function (): array {
        return [
            "INSERT INTO `modules` (`name`, `short_name`, `description`) "
            . "SELECT 'Client Certificates', 'certificates', 'This setting will "
            . "enable or disable the client certificate module. If the module "
            . "is globally disabled, this setting is ignored.' "
            . "FROM DUAL WHERE NOT EXISTS "
            . "(SELECT 1 FROM `modules` WHERE `short_name` = 'certificates')",
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) VALUES "
            . "('FOG_CLIENT_CERTIFICATES_ENABLED','This setting defines if the "
            . "agent''s client certificate module should be enabled on client "
            . "computers. The computers then trust the client certificates that "
            . "are granted to them, and the agent removes the ones that it "
            . "installed and that are no longer granted. (Valid values: 0 or "
            . "1).','1','FOG Client')",
        ];
    },
];
