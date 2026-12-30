<?php
/**
 * The descriptions of the built-in client modules no longer say that the
 * setting is for one host (#4077): Agent/Client Settings shows them for all
 * hosts. Only a stock text changes, so a second run finds nothing.
 */
return [
    'id' => 'gh4077-module-description-text',
    'requires' => [],
    'run' => function (): array {
        return [
            "UPDATE `modules` SET `description` = "
            . "REPLACE(`description`, ' on this specific host', '') "
            . "WHERE `short_name` IN ('autologout','snapinclient',"
            . "'hostregister','hostnamechanger','printermanager','taskreboot',"
            . "'usertracker','powermanagement','software') "
            . "AND `description` LIKE 'This setting will enable or disable "
            . "the % module on this specific host. If the module is globally "
            . "disabled, this setting is ignored.'",
        ];
    },
];
