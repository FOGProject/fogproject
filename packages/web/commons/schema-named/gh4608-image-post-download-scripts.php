<?php

use FOG\Db\DatabaseManager;

return [
    'id' => 'gh4608-image-post-download-scripts',
    'run' => function (): array {
        $statements = [
            'CREATE TABLE IF NOT EXISTS `imagePostDownloadScripts` ('
            . '`imageID` INT NOT NULL, `ownerGroupID` INT NOT NULL, '
            . '`scriptName` VARBINARY(128) NOT NULL, `position` INT UNSIGNED NOT NULL, '
            . '`enabled` TINYINT(1) NOT NULL, '
            . 'PRIMARY KEY (`imageID`, `ownerGroupID`, `scriptName`), '
            . 'UNIQUE KEY `ipsOrder` (`imageID`, `ownerGroupID`, `position`), '
            . 'KEY `ipsScript` (`ownerGroupID`, `scriptName`), '
            . 'CONSTRAINT `ipsImage` FOREIGN KEY (`imageID`) REFERENCES `images` (`imageID`) ON DELETE CASCADE, '
            . 'CONSTRAINT `ipsOwner` FOREIGN KEY (`ownerGroupID`) REFERENCES `nfsGroups` (`ngID`)'
            . ') ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS `deletedImagePostDownloadScriptRefs` ('
            . '`deletedObjectID` INT UNSIGNED NOT NULL, `ownerGroupID` INT NOT NULL, '
            . '`scriptName` VARBINARY(128) NOT NULL, '
            . 'PRIMARY KEY (`deletedObjectID`, `ownerGroupID`, `scriptName`), '
            . 'KEY `dipsScript` (`ownerGroupID`, `scriptName`), '
            . 'CONSTRAINT `dipsObject` FOREIGN KEY (`deletedObjectID`) '
            . 'REFERENCES `deletedObjects` (`doID`) ON DELETE CASCADE, '
            . 'CONSTRAINT `dipsOwner` FOREIGN KEY (`ownerGroupID`) REFERENCES `nfsGroups` (`ngID`)'
            . ') ENGINE=InnoDB',
        ];
        if (!DatabaseManager::getColumns('tasks', 'taskImageScriptPlan')) {
            $statements[] = 'ALTER TABLE `tasks` ADD COLUMN `taskImageScriptPlan` MEDIUMTEXT NULL';
        }
        return $statements;
    },
];
