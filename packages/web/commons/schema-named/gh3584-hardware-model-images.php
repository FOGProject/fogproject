<?php
/**
 * The images of a hardware model, and the boot menu entry that deploys one
 * without a login (#3584).
 *
 * The menu row goes inside the stock Imaging submenu. If an administrator
 * removed that submenu, it goes in the submenu that holds fog.deployimage.
 * If that is in no submenu, the stock Imaging submenu is made again, as the
 * gh3052 step writes it. The entry is never a top level item.
 *
 * The menu row is written only while the table does not exist, and before the
 * table is made. So a second run does not bring back a row that an
 * administrator deleted, and a run that stopped half way does the rest.
 */
return [
    'id' => 'gh3584-hardware-model-images',
    'requires' => ['gh2651-hardware-models', 'gh3052-menu-submenus'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $table = "CREATE TABLE IF NOT EXISTS `hardwareModelImageAssoc` ( "
            . "`hmiaID` int(11) NOT NULL AUTO_INCREMENT, "
            . "`hmiaModelID` int(11) NOT NULL, "
            . "`hmiaImageID` int(11) NOT NULL, "
            . "PRIMARY KEY (`hmiaID`), "
            . "UNIQUE KEY `hmiaModelImage` (`hmiaModelID`,`hmiaImageID`), "
            . "KEY `hmiaImageID` (`hmiaImageID`) "
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC";
        $constraints = static function () {
            return \FOG\Db\SchemaReconciler::applyConstraints(29);
        };
        $res = $db->query(
            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLES` "
            . "WHERE `TABLE_SCHEMA` = DATABASE() "
            . "AND `TABLE_NAME` = 'hardwareModelImageAssoc'"
        );
        if (false !== $res->error) {
            $error = (string)$db->error;
            return [
                function () use ($error) {
                    return $error;
                },
            ];
        }
        if (0 < (int)$res->fetch()->get('c')) {
            return [$table, $constraints];
        }
        $menu = static function () use ($db) {
            $rows = static function (string $sql) use ($db): ?array {
                $res = $db->query($sql);
                return false === $res->error
                    ? (array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
                    : null;
            };
            $there = $rows(
                "SELECT `pxeID` FROM `pxeMenu` "
                . "WHERE BINARY `pxeName` = 'fog.deploymodel'"
            );
            if (null === $there) {
                return (string)$db->error;
            }
            if ($there) {
                return true;
            }
            // The stock Imaging submenu.
            $parent = $rows(
                "SELECT `pxeID` FROM `pxeMenu` "
                . "WHERE BINARY `pxeName` = 'fog.menu.imaging' "
                . "AND `pxeSubmenu` = 1 ORDER BY `pxeID` LIMIT 1"
            );
            // Else the submenu that holds Deploy Image.
            if (null !== $parent && !$parent) {
                $parent = $rows(
                    "SELECT `s`.`pxeID` FROM `pxeMenu` AS `i` "
                    . "INNER JOIN `pxeMenu` AS `s` "
                    . "ON `s`.`pxeID` = `i`.`pxeParentID` "
                    . "AND `s`.`pxeSubmenu` = 1 "
                    . "WHERE BINARY `i`.`pxeName` = 'fog.deployimage' "
                    . "ORDER BY `i`.`pxeID` LIMIT 1"
                );
            }
            if (null === $parent) {
                return (string)$db->error;
            }
            if ($parent) {
                $parentID = (int)$parent[0]['pxeID'];
            } else {
                $res = $db->query(
                    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                    . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                    . "`pxeDefault`, `pxeHotKeyEnable`, "
                    . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                    . "`pxeSubmenu`, `pxeWinpeID`) VALUES "
                    . "('fog.menu.imaging', 'Imaging', '', 2, NULL, 0, '0', "
                    . "'', 1, NULL, 1, NULL)"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                $parentID = $db->insertId();
            }
            // The item posts no login. It posts its own strings, because a
            // menu item does not use the parameters of the other chains.
            // The iPXE smbios names are the System Version and the Baseboard
            // Product of the SMBIOS table.
            $params = 'params' . "\n"
                . 'param mac0 ${net0/mac}' . "\n"
                . 'param arch ${arch}' . "\n"
                . 'param deploymodel 1' . "\n"
                . 'param product ${product}' . "\n"
                . 'param manufacturer ${manufacturer}' . "\n"
                . 'param sysversion ${smbios/1.6.0}' . "\n"
                . 'param mbproductname ${smbios/2.5.0}' . "\n"
                . 'isset ${netX/mac} && param macboot ${netX/mac} ||';
            for ($nic = 1; $nic <= 7; $nic++) {
                $params .= "\n" . sprintf(
                    'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac}'
                    . ' || goto bootme',
                    $nic
                );
            }
            // Order 60: after Windows Setup (50).
            $res = $db->query(
                "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, "
                . "`pxeRegOnly`, `pxeArgs`, `pxeDefault`, "
                . "`pxeHotKeyEnable`, `pxeKeySequence`, `pxeOrder`, "
                . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID`) VALUES "
                . "('fog.deploymodel', 'Deploy by Hardware Model', :params, "
                . "2, NULL, 0, '0', '', 60, :parent, 0, NULL)",
                [],
                [':params' => $params, ':parent' => $parentID]
            );
            return false === $res->error ? true : (string)$db->error;
        };
        return [$menu, $table, $constraints];
    },
];
