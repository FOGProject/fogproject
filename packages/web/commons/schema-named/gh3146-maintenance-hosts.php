<?php

return [
    'id' => 'gh3146-maintenance-hosts',
    'requires' => [],
    'run' => static function (): array {
        $columns = \FOG\Db\DatabaseManager::getColumns('hosts', 'hostMaintenanceOnly');
        $sql = $columns ? [] : [
            'ALTER TABLE `hosts` ADD `hostMaintenanceOnly` tinyint(1) NOT NULL DEFAULT 0',
        ];
        if (!\FOG\Db\DatabaseManager::getColumns('hosts', 'hostMaintenanceSiteID')) {
            $sql[] = 'ALTER TABLE `hosts` ADD `hostMaintenanceSiteID` int(10) unsigned DEFAULT NULL';
        }
        $sql[] = "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_FIRMWARE_MAINTENANCE_HOSTS', 'Enable temporary firmware maintenance hosts.', '0', 'Firmware'), "
            . "('FOG_FIRMWARE_MAINTENANCE_SITE', 'Serving site ID for temporary firmware maintenance.', '0', 'Firmware')";
        return $sql;
    },
];
