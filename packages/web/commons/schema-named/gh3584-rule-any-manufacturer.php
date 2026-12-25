<?php
/**
 * A hardware model rule may name no manufacturer, and the Deploy by Hardware
 * Model boot entry posts the serial number and the asset tag (#3584).
 *
 * hwrManufacturerID NULL is any manufacturer. Every stored rule keeps the
 * manufacturer it has. The foreign key and the unique key stay as they are.
 *
 * The menu row is changed only while it holds the exact text that the step
 * gh3584-hardware-model-images wrote, so an entry an administrator edited is
 * left alone. The boot menu adds the two lines to such an entry when it draws
 * it (IpxeBootMenu::_missingParams()).
 */
return [
    'id' => 'gh3584-rule-any-manufacturer',
    'requires' => ['gh3584-hardware-model-images'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                $res = $db->query(
                    "SELECT `IS_NULLABLE` AS `nullable` "
                    . "FROM `information_schema`.`COLUMNS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'hardwareModelRules' "
                    . "AND `COLUMN_NAME` = 'hwrManufacturerID'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ('NO' !== (string)$res->fetch()->get('nullable')) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `hardwareModelRules` "
                    . "MODIFY `hwrManufacturerID` int(11) NULL DEFAULT NULL"
                );
                return false === $res->error ? true : (string)$db->error;
            },
            static function () use ($db) {
                $head = 'params' . "\n"
                    . 'param mac0 ${net0/mac}' . "\n"
                    . 'param arch ${arch}' . "\n"
                    . 'param deploymodel 1' . "\n"
                    . 'param product ${product}' . "\n"
                    . 'param manufacturer ${manufacturer}' . "\n"
                    . 'param sysversion ${smbios/1.6.0}' . "\n"
                    . 'param mbproductname ${smbios/2.5.0}' . "\n";
                $added = 'param sysserial ${serial}' . "\n"
                    . 'param caseasset ${asset}' . "\n";
                $tail = 'isset ${netX/mac} && param macboot ${netX/mac} ||';
                for ($nic = 1; $nic <= 7; $nic++) {
                    $tail .= "\n" . sprintf(
                        'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac}'
                        . ' || goto bootme',
                        $nic
                    );
                }
                $res = $db->query(
                    "UPDATE `pxeMenu` SET `pxeParams` = :params "
                    . "WHERE BINARY `pxeName` = 'fog.deploymodel' "
                    . "AND BINARY `pxeParams` = :stock",
                    [],
                    [
                        ':params' => $head . $added . $tail,
                        ':stock' => $head . $tail
                    ]
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
