<?php

return [
    'id' => 'gh3089-host-printer-apply',
    'requires' => ['gh3089-remote-printer-catalog'],
    'run' => static function (): array {
        return in_array('paremoteapplied', \FOG\Db\DatabaseManager::tableColumns('printerAssoc'), true)
            ? [] : ['ALTER TABLE `printerAssoc` ADD COLUMN `paRemoteApplied` tinyint(1) NOT NULL DEFAULT 0'];
    },
];
