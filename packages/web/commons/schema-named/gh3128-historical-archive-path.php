<?php

use FOG\Db\DatabaseManager;
use FOG\Db\SchemaReconciler;

return [
    'id' => 'gh3128-historical-archive-path',
    'requires' => ['gh3128-storage-paths'],
    'run' => static function (): array {
        $steps = [];
        if (!DatabaseManager::getColumns('imageArchive', 'iaPathID')) {
            $steps[] = 'ALTER TABLE `imageArchive` ADD COLUMN `iaPathID` int(11) DEFAULT NULL';
        }
        if (!DatabaseManager::getColumns('imageArchiveStats', 'iasStoreID')) {
            // The legacy FTP store uses 0. Existing node totals become its row.
            $steps[] = 'ALTER TABLE `imageArchiveStats` ADD COLUMN `iasStoreID` int(11) NOT NULL DEFAULT 0';
        }
        // Read on its own. SchemaReconciler can add the column before this step
        // runs, and it never changes a key.
        $steps[] = static function () {
            $db = self::$DB; // @phpstan-ignore outOfClass.self
            $found = $db->query(
                'SELECT COUNT(*) AS `n` FROM information_schema.STATISTICS '
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'imageArchiveStats' "
                . "AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = 'iasStoreID'"
            )->fetch()->get('n');
            if ((int)$found > 0) {
                return true;
            }
            $db->query(
                'ALTER TABLE `imageArchiveStats` DROP PRIMARY KEY, '
                . 'ADD PRIMARY KEY (`iasNodeID`, `iasStoreID`)'
            );
            return false === $db->error ? true : $db->error;
        };
        $steps[] = static function () {
            return SchemaReconciler::applyConstraints(39);
        };
        return $steps;
    },
];
