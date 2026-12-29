<?php

use FOG\Db\DatabaseManager;
use FOG\Db\SchemaReconciler;

return [
    'id' => 'gh3128-file-delete-targets',
    'requires' => ['gh3128-storage-paths', 'gh3158-held-file-deletes'],
    'run' => static function (): array {
        $steps = [];
        if (!DatabaseManager::getColumns('fileDeleteQueue', 'fdqTargetsBound')) {
            $steps[] = 'ALTER TABLE `fileDeleteQueue` ADD COLUMN `fdqTargetsBound` tinyint(1) NOT NULL DEFAULT 0';
        }
        $steps[] = 'CREATE TABLE IF NOT EXISTS `fileDeleteTargets` ('
            . '`fdtQueueID` int(11) NOT NULL, `fdtNodeID` int(11) NOT NULL, `fdtPoolID` int(11) DEFAULT NULL, '
            . '`fdtUUID` varchar(128) DEFAULT NULL, `fdtRoot` longtext NOT NULL, `fdtDone` datetime DEFAULT NULL, '
            . 'PRIMARY KEY (`fdtQueueID`, `fdtNodeID`), '
            . 'KEY `fk_fileDeleteTargets_fdtNodeID` (`fdtNodeID`), KEY `fk_fileDeleteTargets_fdtPoolID` (`fdtPoolID`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC';
        $steps[] = static function () {
            return SchemaReconciler::applyConstraints(40);
        };
        return $steps;
    },
];
