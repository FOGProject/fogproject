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
            $steps[] = 'ALTER TABLE `imageArchiveStats` ADD COLUMN `iasStoreID` int(11) NOT NULL DEFAULT 0, '
                . 'DROP PRIMARY KEY, ADD PRIMARY KEY (`iasNodeID`, `iasStoreID`)';
        }
        $steps[] = static function () {
            return SchemaReconciler::applyConstraints(39);
        };
        return $steps;
    },
];
