<?php
/**
 * `certificate` is a bundle item type and has 11 characters, so biType gets
 * wider (#4440, ADR 0073). DatabaseManager has no read of a column's length,
 * so the step reads information_schema and alters only a narrower column.
 */
return [
    'id' => 'gh4440-bundle-item-type',
    'requires' => ['gh4440-certificates'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                $res = $db->query(
                    "SELECT `CHARACTER_MAXIMUM_LENGTH` AS `length` "
                    . "FROM `information_schema`.`COLUMNS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'bundleItems' "
                    . "AND `COLUMN_NAME` = 'biType'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('length') >= 16) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `bundleItems` "
                    . "MODIFY `biType` varchar(16) NOT NULL"
                );
                return false === $res->error ? true : (string)$db->error;
            }
        ];
    },
];
