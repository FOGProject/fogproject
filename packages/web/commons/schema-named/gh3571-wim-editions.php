<?php
/**
 * The image that holds the WIM file of an edition (#3571). NULL is an image
 * with its own files, which every image is before this step. RESTRICT: an
 * owner with editions cannot be deleted.
 */
return [
    'id' => 'gh3571-wim-editions',
    'requires' => ['gh3574-wim-import'],
    'run' => function (): array {
        return [
            static function () {
                $columns = \FOG\Db\DatabaseManager::getColumns(
                    'images',
                    'imageWimSourceID'
                );
                if ($columns > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query(
                    'ALTER TABLE `images` '
                    . 'ADD COLUMN `imageWimSourceID` INT(11) NULL DEFAULT NULL'
                );
                return false === $db->error ? true : $db->error;
            },
            static function () {
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $found = $db->query(
                    'SELECT COUNT(*) AS `n` FROM information_schema.TABLE_CONSTRAINTS '
                    . "WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'images' "
                    . "AND CONSTRAINT_NAME = 'fk_images_imageWimSourceID'"
                )->fetch()->get('n');
                if ((int)$found > 0) {
                    return true;
                }
                $db->query(
                    'ALTER TABLE `images` '
                    . 'ADD CONSTRAINT `fk_images_imageWimSourceID` '
                    . 'FOREIGN KEY (`imageWimSourceID`) REFERENCES `images` (`imageID`) '
                    . 'ON DELETE RESTRICT'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
