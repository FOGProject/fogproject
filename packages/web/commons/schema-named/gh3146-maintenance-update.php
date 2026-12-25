<?php

return [
    'id' => 'gh3146-maintenance-update',
    'requires' => ['gh3146-maintenance-inventory'],
    'run' => static function (): array {
        $sql = [];
        if (!\FOG\Db\DatabaseManager::getColumns('tasks', 'taskMaintenanceGrants')) {
            $sql[] = 'ALTER TABLE `tasks` ADD `taskMaintenanceGrants` longtext DEFAULT NULL';
        }
        $sql[] = "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_FIRMWARE_MAINTENANCE_UPDATE', 'Allow temporary hosts to install approved firmware.', '0', 'Firmware')";
        $name = 'fog.fwmaintenance.update';
        $script = "login\nparams\nparam mac0 \${net0/mac}\nparam arch \${arch}\n"
            . "param platform \${platform}\nparam buildarch \${buildarch}\n"
            . "param product \${product}\nparam manufacturer \${manufacturer}\n"
            . "param sysversion \${smbios/1.6.0}\nparam mbproductname \${smbios/2.5.0}\n"
            . "param ipxever \${version}\nparam filename \${filename}\n"
            . "param username \${username}\nparam password \${password}\nparam fwTask 1\n"
            . "param fwtype maintenance-update\n"
            . "param sysuuid \${uuid}\nparam sysserial \${serial}\n"
            . "param mbserial \${board-serial}\nparam caseasset \${asset}\n";
        for ($i = 0; $i < \FOG\Base\SmbiosIdentity::MEMORY_INSTANCES; $i++) {
            $script .= "param memserial$i \${smbios/$i.17.24.0}\n";
        }
        $script .= "isset \${netX/mac} && param macboot \${netX/mac} ||";
        foreach (range(1, 7) as $nic) {
            $script .= "\nisset \${net$nic/mac} && param mac$nic \${net$nic/mac} || goto bootme";
        }
        $sql[] = "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, "
            . "`pxeArgs`, `pxeDefault`, `pxeHotKeyEnable`, `pxeKeySequence`) "
            . "SELECT '$name', 'Update Approved Firmware (unregistered)', '$script', 0, NULL, 0, '0', '' FROM DUAL "
            . "WHERE NOT EXISTS (SELECT 1 FROM `pxeMenu` WHERE `pxeName` = '$name')";
        return $sql;
    },
];
