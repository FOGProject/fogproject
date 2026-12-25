<?php
// The capture settings describe the bytes of a generation. NULL records that
// the settings were never captured. A source holds one archive for one owner.
return [
    'id' => 'gh3129-deployment-sources',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $addSettings = static function (string $table, string $column) use ($db) {
            return static function () use ($db, $table, $column) {
                if (\FOG\Db\DatabaseManager::getColumns($table, $column)) {
                    return true;
                }
                $result = $db->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` text DEFAULT NULL");
                return false === $result->error ? true : (string)$db->error;
            };
        };
        return [
            $addSettings('images', 'imageCaptureSettings'),
            $addSettings('imageArchive', 'iaCaptureSettings'),
            'CREATE TABLE IF NOT EXISTS `imageDeploySources` ('
            . ' `idsID` int(11) NOT NULL AUTO_INCREMENT,'
            . ' `idsArchiveID` int(11) NOT NULL,'
            . ' `idsOwnerType` varchar(16) NOT NULL,'
            . ' `idsOwnerID` int(11) NOT NULL,'
            . ' `idsRoot` text NOT NULL,'
            . ' `idsSettings` text NOT NULL,'
            . " `idsState` varchar(16) NOT NULL DEFAULT 'preparing',"
            . ' PRIMARY KEY (`idsID`), UNIQUE KEY `idsOwner` (`idsOwnerType`,`idsOwnerID`),'
            . ' KEY `idsArchiveState` (`idsArchiveID`,`idsState`)'
            . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
        ];
    },
];
