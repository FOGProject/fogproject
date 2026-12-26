<?php
/**
 * images.imageCleanBootEntries has a third value, 2 (#3989), so it is no
 * boolean and may not be tinyint(1), which the API answers as true or false.
 *
 * 0, 1 and 2 stay. Any other value was off, so it becomes 0. A negative one
 * would also stop the ALTER.
 */
return [
    'id' => 'gh3989-clean-boot-entries-modes',
    'requires' => ['gh3567-clean-boot-entries'],
    'run' => function (): array {
        $db = self::$DB; // @phpstan-ignore outOfClass.self
        $done = $db->query(
            "SELECT COUNT(*) AS `total` FROM `information_schema`.`COLUMNS` "
            . "WHERE `TABLE_SCHEMA` = DATABASE() "
            . "AND `TABLE_NAME` = 'images' "
            . "AND `COLUMN_NAME` = 'imageCleanBootEntries' "
            . "AND `COLUMN_TYPE` LIKE '%unsigned%'"
        )->fetch()->get('total');
        if ((int)$done > 0) {
            return [];
        }
        return [
            "UPDATE `images` SET `imageCleanBootEntries` = 0 "
            . "WHERE `imageCleanBootEntries` NOT IN (0, 1, 2)",
            "ALTER TABLE `images` MODIFY `imageCleanBootEntries` "
            . "tinyint(3) unsigned NOT NULL DEFAULT 0",
        ];
    },
];
