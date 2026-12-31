<?php
/**
 * images.imageDataState has three values, 0, 1 and 2 (#4049), so it is no
 * boolean and may not be tinyint(1), which the API answers as true or false.
 * Every stored value stays.
 */
return [
    'id' => 'gh4049-image-data-state-modes',
    'requires' => ['gh3643-image-data-state'],
    'run' => function (): array {
        $todo = self::$DB->query( // @phpstan-ignore outOfClass.self
            "SELECT COUNT(*) AS `total` FROM `information_schema`.`COLUMNS` "
            . "WHERE `TABLE_SCHEMA` = DATABASE() "
            . "AND `TABLE_NAME` = 'images' "
            . "AND `COLUMN_NAME` = 'imageDataState' "
            . "AND `COLUMN_TYPE` LIKE 'tinyint(1)%'"
        )->fetch()->get('total');
        if ((int)$todo < 1) {
            return [];
        }
        return [
            "ALTER TABLE `images` MODIFY `imageDataState` "
            . "tinyint(4) NOT NULL DEFAULT 0",
        ];
    },
];
