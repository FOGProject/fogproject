<?php

return [
    'id' => 'gh3146-maintenance-inventory',
    'requires' => ['gh3146-maintenance-hosts'],
    'run' => static function (): array {
        $sql = [];
        if (!\FOG\Db\DatabaseManager::getColumns('tasks', 'taskMaintenanceMode')) {
            $sql[] = 'ALTER TABLE `tasks` ADD `taskMaintenanceMode` varchar(16) DEFAULT NULL';
        }
        $sql[] = "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
            . "('FOG_FIRMWARE_MAINTENANCE_INVENTORY', 'Allow temporary hosts to inventory installed firmware.', '0', 'Firmware'), "
            . "('FOG_FIRMWARE_MAINTENANCE_AVAILABILITY', 'Allow temporary hosts to check for firmware releases.', '0', 'Firmware')";
        foreach ([
            'inventory' => 'Firmware Inventory (unregistered)',
            'availability' => 'Check Firmware Availability (unregistered)',
        ] as $mode => $label) {
            $name = 'fog.fwmaintenance.' . $mode;
            // The fields of IpxeBootMenu::_chainParams(), all before the NIC
            // lines: the first absent NIC jumps to :bootme, and what stands
            // after it is not sent.
            $script = "login\nparams\nparam mac0 \${net0/mac}\nparam arch \${arch}\n"
                . "param platform \${platform}\nparam buildarch \${buildarch}\n"
                . "param product \${product}\nparam manufacturer \${manufacturer}\n"
                . "param ipxever \${version}\nparam filename \${filename}\n"
                . "param username \${username}\nparam password \${password}\nparam fwTask 1\n"
                . "param fwtype maintenance-$mode\n"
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
                . "SELECT '$name', '$label', '$script', 0, NULL, 0, '0', '' FROM DUAL "
                . "WHERE NOT EXISTS (SELECT 1 FROM `pxeMenu` WHERE `pxeName` = '$name')";
        }
        return $sql;
    },
];
