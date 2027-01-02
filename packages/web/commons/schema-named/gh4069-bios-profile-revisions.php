<?php

return [
    'id' => 'gh4069-bios-profile-revisions',
    'requires' => ['gh2651-hardware-models'],
    'run' => static function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `hardwareModelBiosProfiles` ( '
            . '`hbpID` int(11) NOT NULL AUTO_INCREMENT, '
            . '`hbpModelID` int(11) DEFAULT NULL, '
            . '`hbpName` varchar(128) NOT NULL, '
            . '`hbpDefaultModelID` int(11) DEFAULT NULL, '
            . 'PRIMARY KEY (`hbpID`), UNIQUE KEY `hbpModelName` (`hbpModelID`,`hbpName`), '
            . 'UNIQUE KEY `hbpDefaultModelID` (`hbpDefaultModelID`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            'CREATE TABLE IF NOT EXISTS `biosProfileTasks` ( '
            . '`bptTaskID` int(11) NOT NULL, '
            . '`bptModelID` int(11) NOT NULL, '
            . '`bptRevisionID` int(11) DEFAULT NULL, '
            . '`bptStarted` bigint NOT NULL DEFAULT 0, '
            . '`bptAttempt` char(64) NOT NULL DEFAULT \'\', '
            . '`bptResult` mediumtext DEFAULT NULL, '
            . 'PRIMARY KEY (`bptTaskID`), KEY `bptRevisionID` (`bptRevisionID`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            'CREATE TABLE IF NOT EXISTS `biosProfileObservations` ( '
            . '`bpoID` int(11) NOT NULL AUTO_INCREMENT, '
            . '`bpoTaskID` int(11) NOT NULL, '
            . '`bpoHostID` int(11) NOT NULL, '
            . '`bpoModelID` int(11) DEFAULT NULL, '
            . '`bpoObserved` bigint NOT NULL, '
            . '`bpoBody` mediumtext NOT NULL, '
            . 'PRIMARY KEY (`bpoID`), KEY `bpoModelID` (`bpoModelID`), '
            . 'UNIQUE KEY `bpoTaskID` (`bpoTaskID`), KEY `bpoHostID` (`bpoHostID`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            "INSERT IGNORE INTO `taskTypes` "
            . "(`ttID`,`ttName`,`ttDescription`,`ttIcon`,`ttKernel`,"
            . "`ttKernelArgs`,`ttType`,`ttIsAdvanced`,`ttIsAccess`) VALUES "
            . "(33,'BIOS Profile Read and Compare','Reads BIOS settings and compares an optional profile revision.',"
            . "'list-check','','mode=biosprofile','fog','1','both')",
            'CREATE TABLE IF NOT EXISTS `hardwareModelBiosProfileRevisions` ( '
            . '`hbrID` int(11) NOT NULL AUTO_INCREMENT, '
            . '`hbrProfileID` int(11) NOT NULL, '
            . '`hbrBody` mediumtext NOT NULL, '
            . 'PRIMARY KEY (`hbrID`), KEY `hbrProfileID` (`hbrProfileID`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(48);
            },
        ];
    },
];
